<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\API\Exceptions\FeeRefused;
use Plugins\SchoolFees\Application\Services\FeeService;
use Plugins\SchoolFees\Domain\Calendar\SchoolCalendar;
use Plugins\SchoolFees\Infrastructure\Persistence\DailyRateRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\FeeCatalogueRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\PaymentRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\SchoolCurrencyRepository;
use Plugins\SchoolFees\Tests\Support\FixedReceiptNumbers;
use Plugins\SchoolFees\Tests\Support\FrozenClock;
use Plugins\SchoolFees\Tests\Support\FrozenIdentity;
use Plugins\SchoolFees\Tests\Support\SqliteDatabase;

/**
 * THE SCHOOL'S BILLING CURRENCY, ported from `school_currency`.
 *
 * The contract this suite holds: a currency change decides how a NEW payment is
 * recorded by default and how amounts are rendered from now on. It never
 * rewrites a stored amount, because every stored amount is USD and the currency
 * is the currency a payment was received in.
 *
 * @covers \Plugins\SchoolFees\Application\Services\FeeService
 * @covers \Plugins\SchoolFees\Infrastructure\Persistence\SchoolCurrencyRepository
 */
final class SchoolCurrencyFlowTest extends TestCase
{
    private SqliteDatabase $db;
    private FrozenClock $clock;
    private FixedReceiptNumbers $receipts;

    protected function setUp(): void
    {
        $this->db    = SqliteDatabase::migrated(dirname(__DIR__, 2) . '/database/tenant-template');
        $this->clock = new FrozenClock('2026-11-08 10:00:00');

        $this->db->execute(
            "INSERT INTO payment_types (label, is_default, is_individual, billing_cycle)
             VALUES ('Minerval', 1, 0, 'mensuel')",
        );
        $this->db->execute(
            "INSERT INTO class_type_fees (class_level, payment_type, fee_usd, fee_amount, fee_currency)
             VALUES ('6eme A', 'Minerval', '10.00000000', '0.0000', 'USD')",
        );
        $this->db->execute(
            "INSERT INTO exchange_rates_daily (rate_date, rate_cdf, rate_ugx, source)
             VALUES ('2026-11-08', '2800.0000', '3700.0000', 'saisi')",
        );
    }

    protected function tearDown(): void
    {
        $this->db->discard();
    }

    private function service(): FeeService
    {
        $this->receipts = new FixedReceiptNumbers(['1111111111', '2222222222']);

        return new FeeService(
            catalogueRepository: new FeeCatalogueRepository($this->db),
            payments:            new PaymentRepository($this->db),
            ratesRepository:     new DailyRateRepository($this->db),
            transaction:         new TransactionManager($this->db),
            receipts:            $this->receipts,
            clock:               $this->clock,
            identity:            FrozenIdentity::with(['fees:collect', 'fees:trash', 'fees:currency']),
            calendar:            SchoolCalendar::standard(),
            currencies:          new SchoolCurrencyRepository($this->db),
        );
    }

    #[Test]
    public function a_school_that_never_chose_a_currency_is_billed_in_usd(): void
    {
        // The legacy's own default (`save_school_currency.php:21`, `'USD'`).
        self::assertSame('USD', $this->service()->schoolCurrency());
        self::assertSame(0, $this->rowsIn('school_currency'));
    }

    #[Test]
    public function choosing_a_currency_saves_it_with_its_author_and_the_date(): void
    {
        $service = $this->service();

        self::assertSame('CDF', $service->changeSchoolCurrency('cdf'));
        self::assertSame('CDF', $service->schoolCurrency());

        $row = $this->db->queryOne('SELECT slot, currency, updated_by, updated_at FROM school_currency');
        self::assertSame(1, (int) $row['slot']);
        self::assertSame('CDF', $row['currency']);
        self::assertSame('STF-1', $row['updated_by']);
        self::assertSame('2026-11-08 10:00:00', $row['updated_at']);
    }

    #[Test]
    public function changing_the_currency_again_replaces_the_single_row_rather_than_adding_one(): void
    {
        $service = $this->service();
        $service->changeSchoolCurrency('CDF');
        $service->changeSchoolCurrency('UGX');

        self::assertSame(1, $this->rowsIn('school_currency'), 'singleton: slot = 1 is the only row');
        self::assertSame('UGX', $service->schoolCurrency());
    }

    #[Test]
    public function a_payment_that_names_no_currency_is_recorded_in_the_schools_currency(): void
    {
        $service = $this->service();
        $service->changeSchoolCurrency('CDF');

        $view = $service->receivePayment(
            studentId: 'STU-1', className: '6eme A', feeType: 'Minerval',
            amountUsd: '30.00000000', months: [8, 9, 10], feeTypes: ['Minerval'],
        );

        self::assertSame('30.00000000', $view->amount, 'the amount is still the USD that was paid');
        self::assertSame('CDF', $this->db->queryOne('SELECT currency FROM payments WHERE payment_id = ?', [$view->paymentId])['currency']);
    }

    #[Test]
    public function a_payment_that_names_its_own_currency_keeps_it_whatever_the_school_chose(): void
    {
        $service = $this->service();
        $service->changeSchoolCurrency('CDF');

        $view = $service->receivePayment(
            studentId: 'STU-1', className: '6eme A', feeType: 'Minerval',
            amountUsd: '30.00000000', months: [8, 9, 10], feeTypes: ['Minerval'],
            currency: 'USD',
        );

        self::assertSame('USD', $this->db->queryOne('SELECT currency FROM payments WHERE payment_id = ?', [$view->paymentId])['currency']);
    }

    #[Test]
    public function changing_the_currency_rewrites_no_stored_payment(): void
    {
        $service = $this->service();
        $service->receivePayment(
            studentId: 'STU-1', className: '6eme A', feeType: 'Minerval',
            amountUsd: '30.00000000', months: [8, 9, 10], feeTypes: ['Minerval'],
            currency: 'USD',
        );

        $before = $this->db->query('SELECT * FROM payments ORDER BY id');

        $service->changeSchoolCurrency('UGX');
        $service->changeSchoolCurrency('CDF');

        self::assertNotSame([], $before);
        self::assertSame(
            $before,
            $this->db->query('SELECT * FROM payments ORDER BY id'),
            'every stored payment is byte-for-byte the same after two currency changes',
        );
    }

    #[Test]
    public function an_unknown_currency_is_refused_and_the_saved_one_is_kept(): void
    {
        $service = $this->service();
        $service->changeSchoolCurrency('CDF');

        try {
            $service->changeSchoolCurrency('EUR');
            self::fail('an unknown currency was saved');
        } catch (FeeRefused $e) {
            self::assertSame(422, $e->httpStatus());
        }

        self::assertSame('CDF', $service->schoolCurrency());
    }

    #[Test]
    public function clearing_the_currency_is_refused_rather_than_saved_as_empty(): void
    {
        $service = $this->service();

        try {
            $service->changeSchoolCurrency(null);
            self::fail('an empty currency was saved');
        } catch (FeeRefused $e) {
            self::assertSame(422, $e->httpStatus());
        }

        self::assertSame(0, $this->rowsIn('school_currency'));
    }

    #[Test]
    public function a_later_change_records_the_new_author_and_date(): void
    {
        $this->service()->changeSchoolCurrency('CDF');

        // A different administrator, a day later, changes it again.
        $later = new FeeService(
            catalogueRepository: new FeeCatalogueRepository($this->db),
            payments:            new PaymentRepository($this->db),
            ratesRepository:     new DailyRateRepository($this->db),
            transaction:         new TransactionManager($this->db),
            receipts:            new FixedReceiptNumbers(['1111111111']),
            clock:               new FrozenClock('2026-11-09 08:00:00'),
            identity:            FrozenIdentity::with(['fees:currency'], 'ADM-2'),
            calendar:            SchoolCalendar::standard(),
            currencies:          new SchoolCurrencyRepository($this->db),
        );
        $later->changeSchoolCurrency('UGX');

        $row = $this->db->queryOne('SELECT currency, updated_by, updated_at FROM school_currency');
        self::assertSame('UGX', $row['currency']);
        self::assertSame('ADM-2', $row['updated_by'], 'the last change names its own author');
        self::assertSame('2026-11-09 08:00:00', $row['updated_at']);
    }

    /**
     * The Provider must hand FeeService its currency repository. Without it the
     * setting silently reads as USD and every change is refused as unavailable.
     * Source-level, because the Provider needs the whole kernel container to run.
     */
    #[Test]
    public function the_provider_passes_the_currency_repository_to_the_service(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/Provider.php');

        self::assertMatchesRegularExpression(
            '/currencies:\s+\$c->make\(SchoolCurrencyRepository::class\)/',
            $source,
        );
    }

    #[Test]
    public function the_currency_table_has_no_school_column(): void
    {
        // One school per database. A school_id column would be the tenant column this port removes.
        $columns = array_column($this->db->query('PRAGMA table_info(school_currency)'), 'name');

        self::assertSame(['slot', 'currency', 'updated_by', 'updated_at'], $columns);
    }

    private function rowsIn(string $table): int
    {
        return (int) $this->db->queryOne("SELECT COUNT(*) AS n FROM {$table}")['n'];
    }
}
