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
use Plugins\SchoolFees\Tests\Support\FixedReceiptNumbers;
use Plugins\SchoolFees\Tests\Support\FrozenClock;
use Plugins\SchoolFees\Tests\Support\FrozenIdentity;
use Plugins\SchoolFees\Tests\Support\SqliteDatabase;

/**
 * The whole write path, against a real migrated schema.
 *
 * What these cover that a unit test cannot: that the derived balance survives
 * the round trip through a REAL column, that the duplicate-receipt retry works
 * against the actual unique key, that the conditional UPDATEs count their rows,
 * and that the money figures bound into the INSERT come back out unchanged.
 */
final class PaymentFlowTest extends TestCase
{
    private SqliteDatabase $db;
    private FrozenClock $clock;
    private FixedReceiptNumbers $receipts;

    protected function setUp(): void
    {
        $this->db    = SqliteDatabase::migrated(dirname(__DIR__, 2) . '/database/tenant-template');
        $this->clock = new FrozenClock('2026-11-08 10:00:00');

        // Ten months of minerval at $10 and one uniform at $20 = $120 a year.
        $this->db->execute(
            "INSERT INTO payment_types (label, is_default, is_individual, billing_cycle)
             VALUES ('Minerval', 1, 0, 'mensuel'), ('Uniforme', 0, 0, 'unique')",
        );
        $this->db->execute(
            "INSERT INTO class_type_fees (class_level, payment_type, fee_usd, fee_amount, fee_currency)
             VALUES ('6eme A', 'Minerval', '10.00000000', '0.0000', 'USD'),
                    ('6eme A', 'Uniforme', '20.00000000', '0.0000', 'USD')",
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

    /** @param list<string> $receipts */
    private function service(array $receipts = ['1111111111'], bool $accountant = true): FeeService
    {
        $this->receipts = new FixedReceiptNumbers($receipts);

        return new FeeService(
            catalogueRepository: new FeeCatalogueRepository($this->db),
            payments:            new PaymentRepository($this->db),
            ratesRepository:     new DailyRateRepository($this->db),
            transaction:         new TransactionManager($this->db),
            receipts:            $this->receipts,
            clock:               $this->clock,
            identity:            $accountant
                ? FrozenIdentity::accountant()
                : FrozenIdentity::readOnly(),
            calendar:            SchoolCalendar::standard(),
        );
    }

    #[Test]
    public function test_a_payment_is_recorded_with_the_balance_the_SERVER_derived(): void
    {
        $view = $this->service()->receivePayment(
            studentId: 'STU-1',
            className: '6eme A',
            feeType: 'Minerval',
            amountUsd: '30.00000000',
            months: [8, 9, 10],
            feeTypes: ['Minerval', 'Uniforme'],
        );

        self::assertSame('1111111111', $view->paymentId);
        self::assertSame('30.00000000', $view->amount);
        // $120 charged − $30 paid. NOT a figure any caller supplied.
        self::assertSame('90.00000000', $view->printedBalance);
        self::assertSame([8, 9, 10], $view->months);
        self::assertSame('Jeanne Comptable', $view->recordedByName);

        // And it is what landed in the column, through a REAL.
        $row = $this->db->queryOne(
            "SELECT payment, balance, months, record_state FROM payments WHERE payment_id = '1111111111'",
        );
        self::assertSame('[8,9,10]', $row['months']);
        self::assertSame('live', $row['record_state']);
        self::assertSame(30.0, (float) $row['payment']);
        self::assertSame(90.0, (float) $row['balance']);
    }

    #[Test]
    public function test_the_balance_falls_as_payments_accumulate_and_the_account_agrees(): void
    {
        $service = $this->service(['1111111111', '2222222222', '3333333333']);

        $first  = $service->receivePayment('STU-1', '6eme A', 'Minerval', '40.00000000', [8, 9, 10, 11], ['Minerval', 'Uniforme']);
        $second = $service->receivePayment('STU-1', '6eme A', 'Minerval', '50.00000000', [0, 1, 2], ['Minerval', 'Uniforme']);
        $third  = $service->receivePayment('STU-1', '6eme A', 'Uniforme', '20.00000000', [8], ['Minerval', 'Uniforme']);

        self::assertSame('80.00000000', $first->printedBalance);
        self::assertSame('30.00000000', $second->printedBalance);
        self::assertSame('10.00000000', $third->printedBalance);

        $account = $service->accountFor('STU-1', '6eme A', ['Minerval', 'Uniforme']);
        self::assertSame('120.00000000', $account->charged);
        self::assertSame('110.00000000', $account->paid);
        self::assertSame('10.00000000', $account->outstanding);
        self::assertFalse($account->settled);
        // The last receipt's printed figure and the derived one agree, because
        // nothing changed in between.
        self::assertSame('10.00000000', $account->printedBalance);
        self::assertSame('0.00000000', $account->printedDrift);
    }

    #[Test]
    public function test_an_overpayment_prints_zero_but_the_account_keeps_the_credit(): void
    {
        $view = $this->service()->receivePayment(
            'STU-1', '6eme A', 'Minerval', '150.00000000', [8], ['Minerval', 'Uniforme'],
        );

        // A receipt saying "reste −30,00 USD" reads as an error to a parent.
        self::assertSame('0.00000000', $view->printedBalance);

        // The credit is not lost: the account keeps the sign.
        $account = $this->service()->accountFor('STU-1', '6eme A', ['Minerval', 'Uniforme']);
        self::assertSame('-30.00000000', $account->outstanding);
        self::assertTrue($account->overpaid);
    }

    #[Test]
    public function test_a_duplicate_receipt_number_is_retried_against_the_real_unique_key(): void
    {
        // The first number is handed out twice, so the second INSERT violates
        // `uq_payment_id` and the service must draw again. Unreachable without
        // the seam — a real collision is a 1-in-10^10 event.
        $service = $this->service(['4444444444', '4444444444', '5555555555']);

        $first = $service->receivePayment('STU-1', '6eme A', 'Minerval', '10.00000000', [8], ['Minerval']);
        self::assertSame('4444444444', $first->paymentId);

        $second = $service->receivePayment('STU-1', '6eme A', 'Minerval', '10.00000000', [9], ['Minerval']);
        self::assertSame('5555555555', $second->paymentId, 'the collision was retried, not stored twice');

        // Both payments exist, with different numbers, and nothing was lost.
        self::assertSame(2, (int) $this->db->queryOne('SELECT COUNT(*) AS n FROM payments')['n']);
        self::assertSame(3, $this->receipts->issued(), 'three numbers drawn for two payments');
    }

    #[Test]
    public function test_a_payment_of_an_unrepresentable_amount_is_refused_not_rounded(): void
    {
        // Nine decimal places: the column holds eight. The legacy would
        // `(float)` it and `round(..., 8)` it, silently, so the school would
        // receive a different amount from the one entered.
        $this->expectException(FeeRefused::class);
        $this->service()->receivePayment(
            'STU-1', '6eme A', 'Minerval', '10.000000001', [8], ['Minerval'],
        );
    }

    #[Test]
    public function test_a_month_outside_the_school_year_is_refused(): void
    {
        try {
            $this->service()->receivePayment(
                'STU-1', '6eme A', 'Minerval', '10.00000000', [8, 6], ['Minerval'],
            );
            self::fail('July was accepted as a billed month');
        } catch (FeeRefused $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertStringContainsString('hors de l’année scolaire', $e->getMessage());
        }

        self::assertSame(0, (int) $this->db->queryOne('SELECT COUNT(*) AS n FROM payments')['n']);
    }

    #[Test]
    public function test_a_month_index_that_is_not_a_month_is_refused_rather_than_coerced(): void
    {
        try {
            $this->service()->receivePayment(
                'STU-1', '6eme A', 'Minerval', '10.00000000', [-1], ['Minerval'],
            );
            self::fail('a month index of −1 was accepted');
        } catch (FeeRefused $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertStringContainsString('Mois invalides', $e->getMessage());
        }
    }

    #[Test]
    public function test_a_non_cash_payment_without_a_reference_is_refused(): void
    {
        try {
            $this->service()->receivePayment(
                'STU-1', '6eme A', 'Minerval', '10.00000000', [8], ['Minerval'],
                method: 'mobile',
            );
            self::fail('an unreconcilable mobile-money payment was accepted');
        } catch (FeeRefused $e) {
            self::assertSame(422, $e->httpStatus());
            self::assertStringContainsString('Référence requise', $e->getMessage());
        }

        // With one, it goes through, and the reference is stored.
        $view = $this->service()->receivePayment(
            'STU-1', '6eme A', 'Minerval', '10.00000000', [8], ['Minerval'],
            method: 'mobile', reference: 'MM-77421',
        );
        self::assertSame('mobile', $view->method);
        self::assertSame('MM-77421', $view->reference);
    }

    #[Test]
    public function test_recording_a_payment_needs_the_permission(): void
    {
        $this->expectException(\AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException::class);
        $this->service(accountant: false)->receivePayment(
            'STU-1', '6eme A', 'Minerval', '10.00000000', [8], ['Minerval'],
        );
    }

    #[Test]
    public function test_binning_a_payment_removes_it_from_the_total_and_requires_a_reason(): void
    {
        $service = $this->service(['1111111111']);
        $service->receivePayment('STU-1', '6eme A', 'Minerval', '30.00000000', [8], ['Minerval']);

        self::assertSame('30.00000000', $service->collected()->collected);

        try {
            $service->trashPayment('1111111111', '   ');
            self::fail('a bin with no reason was accepted');
        } catch (FeeRefused $e) {
            self::assertSame(422, $e->httpStatus());
        }

        $view = $service->trashPayment('1111111111', 'Erreur de saisie — montant doublé.');
        self::assertSame('trashed', $view->recordState);
        self::assertSame('Erreur de saisie — montant doublé.', $view->trashReason);

        $total = $service->collected();
        self::assertSame('0.00000000', $total->collected);
        self::assertSame(0, $total->payments);
        self::assertSame(1, $total->excluded, 'a binned row is EXCLUDED, not absent');
    }

    #[Test]
    public function test_binning_twice_is_a_conflict_because_the_UPDATE_carries_its_expected_state(): void
    {
        $service = $this->service(['1111111111']);
        $service->receivePayment('STU-1', '6eme A', 'Minerval', '30.00000000', [8], ['Minerval']);
        $service->trashPayment('1111111111', 'Erreur.');

        try {
            $service->trashPayment('1111111111', 'Encore une erreur.');
            self::fail('the second bin was accepted');
        } catch (FeeRefused $e) {
            self::assertSame(409, $e->httpStatus());
        }

        // The FIRST reason survives. `deletePayment.php` never checks the
        // affected row count, so there the second write overwrites it.
        $row = $this->db->queryOne(
            "SELECT trash_reason FROM payments WHERE payment_id = '1111111111'",
        );
        self::assertSame('Erreur.', $row['trash_reason']);
    }

    #[Test]
    public function test_restoring_keeps_the_reason_and_puts_the_money_back(): void
    {
        $service = $this->service(['1111111111']);
        $service->receivePayment('STU-1', '6eme A', 'Minerval', '30.00000000', [8], ['Minerval']);
        $service->trashPayment('1111111111', 'Erreur de saisie.');

        $view = $service->restorePayment('1111111111');
        self::assertSame('live', $view->recordState);
        // The reason is KEPT: that it was once binned is part of its history.
        self::assertSame('Erreur de saisie.', $view->trashReason);
        self::assertSame('30.00000000', $service->collected()->collected);

        // Restoring twice is a conflict.
        try {
            $service->restorePayment('1111111111');
            self::fail('a second restore was accepted');
        } catch (FeeRefused $e) {
            self::assertSame(409, $e->httpStatus());
        }
    }

    #[Test]
    public function test_a_receipt_reprints_its_franc_figure_at_the_rate_of_the_day_it_was_RECEIVED(): void
    {
        // 40 000 CDF at 2 800 = 14.28571429 USD, received on the 8th.
        $service = $this->service(['1111111111']);
        $service->receivePayment(
            'STU-1', '6eme A', 'Minerval', '14.28571429', [8], ['Minerval'],
            currency: 'CDF',
        );

        // The rate moves the next day.
        $this->db->execute(
            "INSERT INTO exchange_rates_daily (rate_date, rate_cdf, rate_ugx, source)
             VALUES ('2026-11-20', '3100.0000', '3700.0000', 'saisi')",
        );
        $this->clock->set('2026-11-25 09:00:00');

        $view = $this->service()->payment('1111111111');

        // EXACTLY 40 000 CDF back, because the rate of the 8th is used.
        //
        // The round trip 40 000 CDF -> USD at scale 8 -> CDF at scale 4 is
        // lossless here, which is the eight decimal places earning their keep:
        // 14.28571429 x 2800 = 40000.000012, which is 40000.0000 at the
        // column's scale. At two places the dollar figure would have been
        // 14.29 and the reprint 40 012 CDF.
        self::assertSame('40000.0000', $view->displayAmount);

        // `addPayment.php` computes `display_payment` at TODAY's rate — the
        // same figure times 3 100 — so after the rate moved it would print a
        // number nobody ever handed over.
        $atTodaysRate = (float) $view->amount * 3100.0;
        self::assertGreaterThan(44_000.0, $atTodaysRate, 'the wrong answer, for contrast');

        // And the day's rate is still reported as carried forward on the 25th,
        // so a reader can tell the 20th's rate is the one in force.
        self::assertSame('carried_forward', $this->service()->rateOn('2026-11-25')['provenance']);
    }

    #[Test]
    public function test_the_journal_contribution_skips_binned_payments(): void
    {
        $service = $this->service(['1111111111', '2222222222']);
        $service->receivePayment('STU-1', '6eme A', 'Minerval', '30.00000000', [8], ['Minerval']);
        $service->receivePayment('STU-2', '6eme A', 'Minerval', '40.00000000', [8], ['Minerval']);
        $service->trashPayment('2222222222', 'Doublon.');

        $rows = $service->journalBetween('2026-11-01', '2026-11-30');

        self::assertCount(1, $rows);
        self::assertSame('1111111111', $rows[0]->reference);
        self::assertSame('30.00000000', $rows[0]->amount);
        self::assertSame('Minerval', $rows[0]->feeType);
        self::assertSame('cash', $rows[0]->method);
        self::assertSame('2026-11-08', $rows[0]->date);
        // NO ACCOUNT CODE. Classification is accounting.ohada's job.
        self::assertArrayNotHasKey('debit', $rows[0]->toArray());
        self::assertArrayNotHasKey('credit', $rows[0]->toArray());
    }

    #[Test]
    public function test_the_rate_falls_back_to_the_previous_day_and_says_so(): void
    {
        $service = $this->service();

        $set = $service->rateOn('2026-11-08');
        self::assertSame('set', $set['provenance']);
        self::assertSame('2800.0000', $set['cdf']);

        // No row for the 9th: yesterday's rate is in force, FLAGGED.
        $carried = $service->rateOn('2026-11-09');
        self::assertSame('carried_forward', $carried['provenance']);
        self::assertSame('2800.0000', $carried['cdf']);
        self::assertSame('2026-11-09', $carried['date'], 'dated for the day asked about');

        // Before any row at all: the hard-coded constants, also flagged, so a
        // screen can say "taux par défaut" rather than implying agreement.
        $defaulted = $service->rateOn('2020-01-01');
        self::assertSame('default', $defaulted['provenance']);
        self::assertSame('2800.0000', $defaulted['cdf']);
        self::assertSame('3700.0000', $defaulted['ugx']);
    }

    #[Test]
    public function test_the_lock_refuses_to_run_outside_a_transaction(): void
    {
        $repository = new PaymentRepository($this->db);

        self::assertFalse($this->db->inTransaction());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/inside a transaction/');
        $repository->lockPupilLedger('STU-1');
    }

    #[Test]
    public function test_a_failed_write_rolls_back_and_leaves_no_row(): void
    {
        // Exhaust the retry: the same number every time, with a row already
        // holding it. Five attempts then fail and the transaction rolls back.
        $this->db->execute(
            "INSERT INTO payments
                (payment_id, student_id, motife, months, currency, payment_method,
                 payment_ref, payment, balance, edited, status, record_state, time_inserted)
             VALUES ('9999999999', 'STU-9', 'Minerval', '[8]', 'USD', 'cash',
                     '', '5.00000000', '0.00000000', 0, 'active', 'live', '2026-11-01 08:00:00')",
        );

        $service = $this->service(['9999999999']);

        try {
            $service->receivePayment('STU-1', '6eme A', 'Minerval', '30.00000000', [8], ['Minerval']);
            self::fail('an exhausted receipt-number search was not reported');
        } catch (\AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException $e) {
            self::assertStringContainsString('id_exhausted', $e->getMessage());
        }

        // Only the pre-existing row survives.
        self::assertSame(1, (int) $this->db->queryOne('SELECT COUNT(*) AS n FROM payments')['n']);
        self::assertFalse($this->db->inTransaction(), 'the transaction was rolled back');
    }
}
