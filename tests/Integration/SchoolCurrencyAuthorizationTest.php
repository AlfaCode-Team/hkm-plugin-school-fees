<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use PHPUnit\Framework\Attributes\DataProvider;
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
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;

/**
 * WHO MAY CHANGE THE SCHOOL'S CURRENCY. One refusal per method, for each caller
 * who lacks `fees:currency`, asserting the 403 AND that the saved currency did
 * not move.
 *
 * The legacy `public/accounter/api/save_school_currency.php:5` guards the write
 * with `_auth_guard.php`, which admits only an accountant login or an
 * administrator who entered the accountant PIN (`accounter_access_verified`).
 * `public/stocks/_footer.php:59` says so in a comment: changing the billing
 * currency "belongs to" the accounting area.
 *
 * @covers \Plugins\SchoolFees\Application\Services\FeeService
 */
final class SchoolCurrencyAuthorizationTest extends TestCase
{
    private SqliteDatabase $db;

    protected function setUp(): void
    {
        $this->db = SqliteDatabase::migrated(dirname(__DIR__, 2) . '/database/tenant-template');
    }

    protected function tearDown(): void
    {
        $this->db->discard();
    }

    /** @return iterable<string, array{Identity}> */
    public static function callersWithoutTheRight(): iterable
    {
        // The accountant's day-to-day rights are collection and trashing, and
        // they do NOT include the currency: a clerk who can take money has no
        // business re-pricing the school.
        yield 'a guest with no permissions' => [FrozenIdentity::readOnly()];
        yield 'a clerk who collects and trashes' => [FrozenIdentity::accountant()];
    }

    private function service(Identity $identity): FeeService
    {
        return new FeeService(
            catalogueRepository: new FeeCatalogueRepository($this->db),
            payments:            new PaymentRepository($this->db),
            ratesRepository:     new DailyRateRepository($this->db),
            transaction:         new TransactionManager($this->db),
            receipts:            new FixedReceiptNumbers(['1111111111']),
            clock:               new FrozenClock('2026-11-08 10:00:00'),
            identity:            $identity,
            calendar:            SchoolCalendar::standard(),
            currencies:          new SchoolCurrencyRepository($this->db),
        );
    }

    #[DataProvider('callersWithoutTheRight')]
    #[Test]
    public function changing_the_currency_is_refused_without_the_permission(Identity $identity): void
    {
        $service = $this->service($identity);

        try {
            $service->changeSchoolCurrency('CDF');
            self::fail('a caller without fees:currency changed the currency');
        } catch (FeeRefused $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('fees.currency.forbidden', $e->context['reason'] ?? null);
        }

        self::assertSame(0, (int) $this->db->queryOne('SELECT COUNT(*) AS n FROM school_currency')['n'], 'nothing was written');
        self::assertSame('USD', $service->schoolCurrency(), 'the school is still billed in USD');
    }

    #[DataProvider('callersWithoutTheRight')]
    #[Test]
    public function a_refused_change_does_not_move_a_currency_already_saved(Identity $identity): void
    {
        // Saved by an authorised caller, then attempted by an unauthorised one.
        $this->service(FrozenIdentity::with(['fees:currency']))->changeSchoolCurrency('UGX');

        try {
            $this->service($identity)->changeSchoolCurrency('CDF');
            self::fail('a caller without fees:currency overwrote the saved currency');
        } catch (FeeRefused $e) {
            self::assertSame(403, $e->httpStatus());
        }

        self::assertSame('UGX', $this->service($identity)->schoolCurrency());
    }

    #[DataProvider('callersWithoutTheRight')]
    #[Test]
    public function reading_the_currency_is_open_to_any_identified_caller(Identity $identity): void
    {
        // Decision, pinned: the code names a currency, not an amount. The legacy
        // screens that display it were never gated on it.
        self::assertSame('USD', $this->service($identity)->schoolCurrency());
    }
}
