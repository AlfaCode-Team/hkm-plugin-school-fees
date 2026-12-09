<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\Domain\Calendar\SchoolCalendar;
use Plugins\SchoolFees\Domain\Entities\Payment;
use Plugins\SchoolFees\Domain\Fees\BillingCycle;
use Plugins\SchoolFees\Domain\Fees\FeePrice;
use Plugins\SchoolFees\Domain\Fees\FeeResolver;
use Plugins\SchoolFees\Domain\Fees\FeeTable;
use Plugins\SchoolFees\Domain\Ledger\CollectedTotal;
use Plugins\SchoolFees\Domain\Ledger\PaymentMonths;
use Plugins\SchoolFees\Domain\Ledger\PupilAccount;
use Plugins\SchoolFees\Domain\ValueObjects\Actor;
use Plugins\SchoolFees\Domain\ValueObjects\Currency;
use Plugins\SchoolFees\Domain\ValueObjects\DailyRate;
use Plugins\SchoolFees\Domain\ValueObjects\PaymentId;
use Plugins\SchoolFees\Domain\ValueObjects\PaymentMethod;
use Plugins\SchoolFees\Domain\ValueObjects\RecordState;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;

/**
 * What a pupil owes, derived — and the four ways the legacy reads its stored
 * answer instead.
 */
final class PupilAccountTest extends TestCase
{
    private int $nextId = 1;

    private function calendar(): SchoolCalendar
    {
        return SchoolCalendar::standard();
    }

    private function resolver(): FeeResolver
    {
        $table = FeeTable::empty()
            ->withCycle('Minerval', BillingCycle::Monthly)
            ->withCycle('Uniforme', BillingCycle::Once)
            ->withClassTypeFee('6eme A', 'Minerval', FeePrice::dollarsOnly('10.00000000'))
            ->withClassTypeFee('6eme A', 'Uniforme', FeePrice::dollarsOnly('20.00000000'));

        return new FeeResolver($table, DailyRate::defaults('2026-11-08'));
    }

    private function payment(
        string $usd,
        string $printed = '0.00000000',
        string $type = 'Minerval',
        string $status = 'active',
        RecordState $state = RecordState::Live,
        string $at = '2026-11-08 10:00:00',
    ): Payment {
        return Payment::reconstitute(
            id: $this->nextId++,
            paymentId: PaymentId::generate(),
            studentId: 'STU-1',
            feeType: $type,
            schoolYear: '2026-2027',
            months: PaymentMonths::of([8]),
            amount: Usd::of($usd),
            printedBalance: Usd::of($printed),
            currency: Currency::USD,
            method: PaymentMethod::Cash,
            reference: '',
            familyBatchId: null,
            recordedBy: Actor::of('STF-1', 'Comptable'),
            recorderRole: null,
            receivedAt: new \DateTimeImmutable($at),
            edited: false,
            status: $status,
            recordState: $state,
            trashedAt: null,
            trashedBy: null,
            trashReason: null,
        );
    }

    #[Test]
    public function test_what_is_owed_is_the_schedule_minus_the_payments_not_the_stored_balance(): void
    {
        // Ten months of minerval at $10 plus one uniform at $20 = $120.
        $account = PupilAccount::build(
            'STU-1',
            '6eme A',
            ['Minerval', 'Uniforme'],
            [
                // A payment whose PRINTED balance claims the pupil owes nothing.
                $this->payment('30.00000000', printed: '0.00000000'),
            ],
            $this->resolver(),
            $this->calendar(),
        );

        self::assertSame('120.00000000', $account->charged->toDecimal());
        self::assertSame('30.00000000', $account->paid->toDecimal());
        self::assertSame('90.00000000', $account->outstanding()->toDecimal());

        // The browser's figure is kept and reported, never believed.
        self::assertSame('0.00000000', $account->printedBalance->toDecimal());
        self::assertSame('90.00000000', $account->driftAgainstPrinted()->toDecimal());
        self::assertFalse($account->isSettled());
    }

    #[Test]
    public function test_a_payment_of_one_dollar_claiming_a_zero_balance_no_longer_settles_the_account(): void
    {
        // The legacy's exposure, exactly: `{"payment": 1, "balance": 0}`.
        // `addPayment.php` validates `payment > 0` and `balance >= 0`, consults
        // no fee table, and stores both. The pupil then reads as fully paid.
        $account = PupilAccount::build(
            'STU-1',
            '6eme A',
            ['Minerval', 'Uniforme'],
            [$this->payment('1.00000000', printed: '0.00000000')],
            $this->resolver(),
            $this->calendar(),
        );

        self::assertFalse($account->isSettled());
        self::assertSame('119.00000000', $account->outstanding()->toDecimal());
    }

    #[Test]
    public function test_an_overpayment_is_a_negative_outstanding_which_the_legacy_cannot_store(): void
    {
        $account = PupilAccount::build(
            'STU-1',
            '6eme A',
            ['Minerval'],
            [$this->payment('150.00000000')],
            $this->resolver(),
            $this->calendar(),
        );

        self::assertSame('-50.00000000', $account->outstanding()->toDecimal());
        self::assertTrue($account->isOverpaid());
        self::assertTrue($account->isSettled());

        // `addPayment.php` refuses a negative balance outright
        // (`$balanceUSD < 0` → HTTP 400), so the credit is stored as zero and
        // disappears from every screen. The refusal, reproduced:
        $balanceUSD = -50.0;
        self::assertTrue($balanceUSD < 0, 'the legacy would 400 this request');
    }

    #[Test]
    public function test_binned_and_cancelled_payments_do_not_count_but_archived_ones_do(): void
    {
        $payments = [
            $this->payment('10.00000000'),
            $this->payment('10.00000000', status: 'archived'),
            $this->payment('10.00000000', status: 'deleted'),
            $this->payment('10.00000000', status: 'cancelled'),
            $this->payment('10.00000000', state: RecordState::Trashed),
        ];

        $account = PupilAccount::build(
            'STU-1', '6eme A', ['Minerval'], $payments, $this->resolver(), $this->calendar(),
        );

        // active + archived = 20. The archived one counts: the money was
        // received, and `exp_treasury()` fixed exactly this.
        self::assertSame('20.00000000', $account->paid->toDecimal());

        $total = CollectedTotal::over($payments);
        self::assertSame('20.00000000', $total->total->toDecimal());
        self::assertSame(2, $total->payments);
        self::assertSame(3, $total->excluded);
    }

    #[Test]
    public function test_the_dashboards_active_only_filter_would_have_reported_half_of_it(): void
    {
        // The divergence, on the same rows. `accounter_dash.php` filters
        // `status IS NULL OR status = 'active'`; `exp_treasury()` filters
        // `status NOT IN ('deleted','cancelled')`.
        $payments = [
            $this->payment('10.00000000'),
            $this->payment('10.00000000', status: 'archived'),
        ];

        $treasury  = CollectedTotal::over($payments);
        $dashboard = Usd::zero();
        foreach ($payments as $p) {
            if (! $p->isTrashed() && in_array(strtolower($p->status()), ['', 'active'], true)) {
                $dashboard = $dashboard->plus($p->amount());
            }
        }

        self::assertSame('20.00000000', $treasury->total->toDecimal());
        self::assertSame('10.00000000', $dashboard->toDecimal());
        self::assertSame(
            '10.00000000',
            $treasury->total->minus($dashboard)->toDecimal(),
            'the head teacher sees half what the spending ceiling uses',
        );
    }

    #[Test]
    public function test_the_latest_payment_is_chosen_by_instant_then_id_so_a_multi_type_second_is_total(): void
    {
        // A multi-type transaction inserts one row PER TYPE in a loop, all
        // within one second, and `time_inserted` is `NOW()` — one-second
        // granularity. `MAX(time_inserted)` therefore matches SEVERAL rows and
        // the legacy's join on equality returns all of them, double-counting
        // the pupil in the "owing" KPI, while the other KPI uses `MAX(id)` and
        // returns one. Here the tie breaks on the id.
        $a = $this->payment('10.00000000', printed: '90.00000000', at: '2026-11-08 10:00:00');
        $b = $this->payment('20.00000000', printed: '70.00000000', type: 'Uniforme', at: '2026-11-08 10:00:00');

        self::assertSame(
            $a->receivedAt()->format('Y-m-d H:i:s'),
            $b->receivedAt()->format('Y-m-d H:i:s'),
            'the two rows share an instant, as a grouped transaction does',
        );
        self::assertGreaterThan($a->id(), $b->id());

        $account = PupilAccount::build(
            'STU-1', '6eme A', ['Minerval', 'Uniforme'], [$a, $b], $this->resolver(), $this->calendar(),
        );

        // The higher id wins the tie, which is `MAX(id)` — the answer that is
        // unique. Both payments still count towards `paid`.
        self::assertSame('70.00000000', $account->printedBalance->toDecimal());
        self::assertSame('30.00000000', $account->paid->toDecimal());
    }

    #[Test]
    public function test_a_pupil_with_no_payments_has_no_printed_balance_rather_than_a_zero_one(): void
    {
        $account = PupilAccount::build(
            'STU-1', '6eme A', ['Minerval'], [], $this->resolver(), $this->calendar(),
        );

        self::assertFalse($account->printedBalanceKnown);
        self::assertNull($account->toArray()['printed_balance']);
        self::assertNull($account->toArray()['printed_drift']);
        self::assertSame('0.00000000', $account->driftAgainstPrinted()->toDecimal());
        self::assertSame('100.00000000', $account->outstanding()->toDecimal());
    }

    #[Test]
    public function test_a_balance_below_half_a_cent_is_counted_in_both_legacy_kpis_at_once(): void
    {
        // `CAST(balance AS DECIMAL)` in MySQL is `DECIMAL(10,0)`, which ROUNDS.
        // So a balance of 0.49 is 0 → the pupil is "fini". The other KPI casts
        // to `DECIMAL(10,2)` and tests `> 0` → the same pupil is "owing".
        //
        // The cast, reproduced in PHP so the arithmetic is visible rather than
        // asserted about a database this test does not open.
        $castToDecimal0 = static fn (float $v): float => round($v, 0);
        $castToDecimal2 = static fn (float $v): float => round($v, 2);

        $balance = 0.49;
        self::assertSame(0.0, $castToDecimal0($balance), 'counted as fully paid');
        self::assertTrue($castToDecimal2($balance) > 0, 'counted as owing');

        // 0.50 rounds UP, so it is not "fini" — the boundary is half a cent.
        self::assertSame(1.0, $castToDecimal0(0.50));

        // Derived, there is one answer and it is exact.
        $table = FeeTable::empty()
            ->withCycle('Minerval', BillingCycle::Once)
            ->withClassTypeFee('6eme A', 'Minerval', FeePrice::dollarsOnly('10.49000000'));

        $account = PupilAccount::build(
            'STU-1',
            '6eme A',
            ['Minerval'],
            [$this->payment('10.00000000')],
            new FeeResolver($table, DailyRate::defaults('2026-11-08')),
            $this->calendar(),
        );

        self::assertSame('0.49000000', $account->outstanding()->toDecimal());
        self::assertFalse($account->isSettled(), 'owing 0.49 is owing');
    }

    #[Test]
    public function test_per_type_figures_are_available_without_changing_the_total(): void
    {
        $account = PupilAccount::build(
            'STU-1',
            '6eme A',
            ['Minerval', 'Uniforme'],
            [
                $this->payment('50.00000000', type: 'Minerval'),
                $this->payment('20.00000000', type: 'Uniforme'),
            ],
            $this->resolver(),
            $this->calendar(),
        );

        self::assertSame('50.00000000', $account->outstandingFor('Minerval')->toDecimal());
        self::assertSame('0.00000000', $account->outstandingFor('Uniforme')->toDecimal());
        self::assertSame('50.00000000', $account->outstanding()->toDecimal());

        // A type the pupil was never charged is zero, not an error.
        self::assertSame('0.00000000', $account->outstandingFor('Transport')->toDecimal());
    }
}
