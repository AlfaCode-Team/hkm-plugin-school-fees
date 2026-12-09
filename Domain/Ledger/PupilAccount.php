<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Ledger;

use Plugins\SchoolFees\Domain\Calendar\SchoolCalendar;
use Plugins\SchoolFees\Domain\Entities\Payment;
use Plugins\SchoolFees\Domain\Fees\FeeResolver;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;

/**
 * ══════════════════════════════════════════════════════════════════════════
 *  WHAT A PUPIL OWES — DERIVED, NOT STORED.
 * ══════════════════════════════════════════════════════════════════════════
 *
 * For one pupil: what the fee schedule charges them for the year, what they
 * have actually paid, and the difference.
 *
 *     charged     = Σ over fee types of resolver->totalFor(type, the year)
 *     paid        = Σ over live payments of payment->amount()
 *     outstanding = charged − paid        (NEGATIVE means overpaid)
 *
 * ──────────────────────────────────────────────────────────────────────────
 * WHY THIS CLASS EXISTS: `payments.balance` IS AN OPINION THE CLIENT POSTED.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `addPayment.php` takes the balance off the request body
 * (`(float)($body['balance'] ?? 0)`), checks only that it is not negative, and
 * stores it. The server never consults a fee table. So the figure a parent is
 * shown as "reste à payer" is whatever the browser last computed, and the fee
 * catalogue is advisory: a caller posting `{"payment": 1, "balance": 0}`
 * records a pupil as fully paid for one dollar.
 *
 * It is then read back four different ways on one screen —
 * {@see Payment::printedBalance()} lists them — and the sharpest is
 * `CAST(balance AS DECIMAL)`, which is `DECIMAL(10,0)` in MySQL, so every
 * balance below 0.50 is counted as nil. A pupil owing $0.49 appears in the
 * "fully paid" KPI AND in the "owing" KPI, side by side.
 *
 * Deriving removes all of it. The fee schedule is the authority on what is
 * owed; the ledger is the authority on what came in; the difference is
 * arithmetic nobody can post.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * WHAT DERIVING COSTS, STATED PLAINLY.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * A stored balance is a snapshot of a rule AT A MOMENT. A derived one moves
 * when the rule moves — so if a school raises the minerval in February, every
 * pupil's outstanding figure changes retroactively, including for months
 * already paid. The legacy's stored figure does not, which is the one genuine
 * advantage it has.
 *
 * This port does not pretend otherwise. `charged()` is computed against the fee
 * schedule AS IT IS NOW, and {@see Plugins\SchoolFees\Domain\Entities\Payment
 * ::printedBalance()} keeps every historical figure so a receipt reprints
 * exactly as issued. A school that changes a price mid-year has changed what
 * its pupils owe; the two figures differing is the honest report of that, and
 * {@see driftAgainstPrinted()} is how the module can say by how much.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * ONE PUPIL, ONE YEAR, ALL TYPES. Not per-type, because a parent pays a
 * SCHOOL, not a line item: the legacy's own `savePaymentGroup.php` exists
 * because one transaction covers several types, and the dashboard's "owing"
 * KPI is per pupil. Per-type figures are available through
 * {@see chargedByType()} for the detail view that needs them.
 */
final readonly class PupilAccount
{
    /**
     * @param array<string, Usd> $chargedByType fee label → charged for the year
     * @param array<string, Usd> $paidByType    fee label → received
     */
    private function __construct(
        public string $studentId,
        public string $className,
        public Usd $charged,
        public Usd $paid,
        private array $chargedByType,
        private array $paidByType,
        public Usd $printedBalance,
        public bool $printedBalanceKnown,
    ) {}

    /**
     * Build the account.
     *
     * @param iterable<string>  $feeTypes  the labels this pupil is charged — the
     *                                     caller decides, because entitlement
     *                                     (does this pupil board?) belongs to
     *                                     other modules
     * @param iterable<Payment> $payments  every payment on file for the pupil;
     *                                     trashed and cancelled ones are
     *                                     filtered HERE so the caller cannot
     *                                     forget to
     */
    public static function build(
        string $studentId,
        string $className,
        iterable $feeTypes,
        iterable $payments,
        FeeResolver $resolver,
        SchoolCalendar $calendar,
    ): self {
        $chargedByType = [];
        $charged       = Usd::zero();

        foreach ($feeTypes as $type) {
            $amount = $resolver->totalFor(
                $className,
                $type,
                $calendar->months,
                $calendar,
                $studentId,
            );

            $chargedByType[$type] = $amount;
            $charged              = $charged->plus($amount);
        }

        $paidByType = [];
        $paid       = Usd::zero();
        // The most recent LIVE payment's printed balance, for the drift report.
        $printed      = Usd::zero();
        $printedKnown = false;
        $latest       = null;

        foreach ($payments as $payment) {
            if (! $payment->countsAsCollected()) {
                continue;
            }

            $type               = $payment->feeType();
            $paidByType[$type]  = ($paidByType[$type] ?? Usd::zero())->plus($payment->amount());
            $paid               = $paid->plus($payment->amount());

            // "Latest" by the RECEIVED INSTANT, then by the row id. The legacy
            // has two incompatible answers to this — `MAX(id)` for one KPI and
            // `MAX(time_inserted)` for the other — and `time_inserted` has
            // one-second granularity while a multi-type transaction inserts
            // several rows inside one second, so the time-based answer returns
            // SEVERAL rows for one pupil and double-counts them. Ordering by
            // the instant and breaking ties on the id is total.
            if ($latest === null || self::isLater($payment, $latest)) {
                $latest       = $payment;
                $printed      = $payment->printedBalance();
                $printedKnown = true;
            }
        }

        return new self(
            $studentId,
            $className,
            $charged,
            $paid,
            $chargedByType,
            $paidByType,
            $printed,
            $printedKnown,
        );
    }

    /**
     * What is still owed. NEGATIVE means the parent has overpaid.
     *
     * The sign is kept rather than floored at zero, because an overpayment is a
     * credit the school holds and a parent can ask about. The legacy cannot
     * express it: `addPayment.php` refuses a negative balance outright
     * (`$balanceUSD < 0` → 400), so an overpayment is stored as a balance of
     * zero and the credit disappears from every screen.
     */
    public function outstanding(): Usd
    {
        return $this->charged->minus($this->paid);
    }

    public function isSettled(): bool
    {
        return ! $this->outstanding()->isPositive();
    }

    public function isOverpaid(): bool
    {
        return $this->outstanding()->isNegative();
    }

    /** What the pupil still owes on ONE fee type. */
    public function outstandingFor(string $feeType): Usd
    {
        return ($this->chargedByType[$feeType] ?? Usd::zero())
            ->minus($this->paidByType[$feeType] ?? Usd::zero());
    }

    /** @return array<string, Usd> */
    public function chargedByType(): array
    {
        return $this->chargedByType;
    }

    /** @return array<string, Usd> */
    public function paidByType(): array
    {
        return $this->paidByType;
    }

    /**
     * How far the last receipt's printed figure is from the derived one.
     *
     * `Usd::zero()` when they agree, and when there is no payment on file to
     * compare against — {@see $printedBalanceKnown} distinguishes those.
     *
     * NOT an error condition. A non-zero drift means one of three things, and
     * the module cannot tell which: a price changed since the receipt, the
     * browser's arithmetic differed from the schedule's, or a figure was posted
     * that the schedule never produced. All three are worth a school knowing
     * about, which is why this is reported rather than reconciled away.
     */
    public function driftAgainstPrinted(): Usd
    {
        return $this->printedBalanceKnown
            ? $this->outstanding()->minus($this->printedBalance)
            : Usd::zero();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'student_id'   => $this->studentId,
            'class_level'  => $this->className,
            'charged'      => $this->charged->toDecimal(),
            'paid'         => $this->paid->toDecimal(),
            'outstanding'  => $this->outstanding()->toDecimal(),
            'settled'      => $this->isSettled(),
            'overpaid'     => $this->isOverpaid(),
            'by_type'      => array_map(
                fn (Usd $charged, string $type): array => [
                    'charged'     => $charged->toDecimal(),
                    'paid'        => ($this->paidByType[$type] ?? Usd::zero())->toDecimal(),
                    'outstanding' => $this->outstandingFor($type)->toDecimal(),
                ],
                $this->chargedByType,
                array_keys($this->chargedByType),
            ),
            // Reported, never used as an input. See the class docblock.
            'printed_balance' => $this->printedBalanceKnown
                ? $this->printedBalance->toDecimal()
                : null,
            'printed_drift'   => $this->printedBalanceKnown
                ? $this->driftAgainstPrinted()->toDecimal()
                : null,
        ];
    }

    private static function isLater(Payment $candidate, Payment $incumbent): bool
    {
        if ($candidate->receivedAt() > $incumbent->receivedAt()) {
            return true;
        }

        if ($candidate->receivedAt() < $incumbent->receivedAt()) {
            return false;
        }

        return ($candidate->id() ?? 0) > ($incumbent->id() ?? 0);
    }
}
