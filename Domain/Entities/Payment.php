<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Entities;

use Plugins\SchoolFees\Domain\Exceptions\FeeRuleViolation;
use Plugins\SchoolFees\Domain\Ledger\PaymentMonths;
use Plugins\SchoolFees\Domain\ValueObjects\Actor;
use Plugins\SchoolFees\Domain\ValueObjects\Currency;
use Plugins\SchoolFees\Domain\ValueObjects\PaymentMethod;
use Plugins\SchoolFees\Domain\ValueObjects\PaymentId;
use Plugins\SchoolFees\Domain\ValueObjects\RecordState;
use Plugins\SchoolFees\Domain\ValueObjects\RecorderRole;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;

/**
 * One row of the ledger: money received, for one pupil, for one fee type.
 *
 * ══════════════════════════════════════════════════════════════════════════
 *  WHAT THE LEGACY STORES AND WHAT IT MEANS
 * ══════════════════════════════════════════════════════════════════════════
 *
 * `addPayment.php` writes two USD figures, and only one of them is a fact:
 *
 *   `payment`  what was handed over. A FACT, in dollars, converted at the rate
 *              of the day it was received and never revalued. Correct, and the
 *              legacy's reasoning is right: *"Un paiement est stocké en USD,
 *              converti au taux du jour où il a été reçu. Changer le taux
 *              demain ne le modifie pas — et ne doit pas le modifier."*
 *
 *   `balance`  what the pupil still owed AFTERWARDS — according to the browser.
 *              Taken straight off the request body, bounded only by `>= 0`, and
 *              never checked against the fee tables. It is an OPINION the
 *              client posted, stored as if it were a fact.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE BALANCE IS KEPT, AND IS NEVER THE ANSWER TO "WHAT DOES THIS PUPIL OWE".
 * ──────────────────────────────────────────────────────────────────────────
 *
 * It is kept because a receipt must reprint the figure that was printed on it
 * — a parent holding a slip saying "reste 15,00 USD" is entitled to find that
 * number in the ledger, even when it was wrong. {@see printedBalance()} is
 * therefore named for what it is, and deliberately awkward to mistake for a
 * live figure.
 *
 * What a pupil owes is derived, by {@see Plugins\SchoolFees\Domain\Ledger
 * \PupilAccount}, from the fee schedule and the sum of payments. The legacy
 * cannot do that, and the cost is visible on its own dashboard: four queries
 * over this one column, each reading it differently —
 *
 *   `CAST(balance AS DECIMAL(10,2))`  the total outstanding
 *   `CAST(balance AS DECIMAL)`        "pupils fully paid", i.e. DECIMAL(10,0),
 *                                     so every balance under 0.50 counts as nil
 *   `CAST(p1.balance AS DECIMAL(10,2))` "pupils owing", `> 0`
 *   `CAST(balance AS DECIMAL(12,2))`  the bookstore's paid/unpaid test
 *
 * A pupil owing $0.49 is therefore counted BY BOTH the "fully paid" and the
 * "owing" KPIs, side by side on one screen. Measured in
 * {@see tests/Integration/BalanceReadingTest}.
 *
 * And the two KPIs pick "the latest payment" by different columns — `MAX(id)`
 * for the total, `MAX(time_inserted)` for the count — so a multi-type
 * transaction, which inserts several rows inside one second, is counted once by
 * one and several times by the other.
 *
 * ══════════════════════════════════════════════════════════════════════════
 *  NO CLOCK INSIDE
 * ══════════════════════════════════════════════════════════════════════════
 *
 * `receivedAt` is given. A payment RECORDS an instant; it does no arithmetic on
 * one, so there is nothing here for a clock to make testable — and taking one
 * would let the entity date a payment itself, which is how a backdated receipt
 * gets written without anybody choosing to.
 */
final class Payment
{
    private function __construct(
        private readonly ?int $id,
        private readonly PaymentId $paymentId,
        private readonly string $studentId,
        /** The fee LABEL. `payments.motife`. */
        private readonly string $feeType,
        private readonly ?string $schoolYear,
        private readonly PaymentMonths $months,
        /** What was received, in USD, at the rate of the day. */
        private readonly Usd $amount,
        /** What the receipt said was still owed. An opinion, kept verbatim. */
        private readonly Usd $printedBalance,
        /** The currency the money was handed over in. */
        private readonly Currency $currency,
        private readonly PaymentMethod $method,
        private readonly string $reference,
        private readonly ?string $familyBatchId,
        private readonly Actor $recordedBy,
        private readonly ?RecorderRole $recorderRole,
        private readonly \DateTimeImmutable $receivedAt,
        private bool $edited,
        private string $status,
        private RecordState $recordState,
        private ?\DateTimeImmutable $trashedAt,
        private ?string $trashedBy,
        private ?string $trashReason,
    ) {}

    /**
     * Record money received.
     *
     * @param Usd $balance the figure to PRINT. The service passes the figure it
     *                     derived from the fee schedule, not one a caller sent.
     * @throws FeeRuleViolation 422
     */
    public static function receive(
        PaymentId $paymentId,
        string $studentId,
        string $feeType,
        Usd $amount,
        Usd $balance,
        PaymentMonths $months,
        Currency $currency,
        PaymentMethod $method,
        \DateTimeImmutable $receivedAt,
        Actor $recordedBy,
        ?RecorderRole $recorderRole = null,
        string $reference = '',
        ?string $schoolYear = null,
        ?string $familyBatchId = null,
        bool $partOfGroup = false,
    ): self {
        $studentId = trim($studentId);
        $feeType   = trim($feeType);

        if ($studentId === '') {
            throw FeeRuleViolation::invalid('Élève manquant.');
        }

        if ($feeType === '') {
            throw FeeRuleViolation::invalid('Type de frais manquant.');
        }

        if ($amount->isNegative()) {
            throw FeeRuleViolation::invalid('Un encaissement ne peut pas être négatif.');
        }

        if ($balance->isNegative()) {
            throw FeeRuleViolation::invalid('Un solde ne peut pas être négatif.');
        }

        // ZERO IS LEGITIMATE ONLY INSIDE A MULTI-TYPE TRANSACTION, and the
        // legacy's own rule is exactly right: *"A type inside a multi-type
        // transaction may be recorded with nothing collected (the accountant
        // enters 0 or '-'), so zero is legitimate there. A standalone payment
        // of zero still means nothing and stays rejected."*
        //
        // What is NOT kept is how it decides: `$zeroAutorise = $typesCount > 1`,
        // where `types_count` is a number the CLIENT sends. Anyone can post
        // `types_count: 2` and record a payment of nothing. Here the flag comes
        // from the service, which knows whether it is writing a group.
        if (! $partOfGroup && ! $amount->isPositive()) {
            throw FeeRuleViolation::invalid(
                'Un encaissement isolé de zéro n’enregistre rien : indiquez un montant.',
            );
        }

        // A reference is REQUIRED for anything but cash, which the legacy also
        // enforces and for the right reason — an untraceable non-cash payment
        // *"filed as unreconcilable"* is worse than a refused one.
        $reference = trim($reference);
        if ($method !== PaymentMethod::Cash && $reference === '') {
            throw FeeRuleViolation::invalid(
                'Référence requise pour ce mode de paiement (transaction, mobile money, numéro de chèque).',
            );
        }
        if ($method === PaymentMethod::Cash) {
            $reference = '';
        }

        return new self(
            id: null,
            paymentId: $paymentId,
            studentId: $studentId,
            // mb_substr, not substr: the column is sized in CHARACTERS and the
            // labels carry accents ("Frais de développement"). Cutting bytes
            // would split a two-byte 'é' and store an invalid sequence.
            feeType: mb_substr($feeType, 0, 100),
            schoolYear: ($schoolYear !== null && trim($schoolYear) !== '')
                ? mb_substr(trim($schoolYear), 0, 20)
                : null,
            months: $months,
            amount: $amount,
            printedBalance: $balance,
            currency: $currency,
            method: $method,
            reference: mb_substr($reference, 0, 128),
            familyBatchId: ($familyBatchId !== null && trim($familyBatchId) !== '')
                ? mb_substr(trim($familyBatchId), 0, 64)
                : null,
            recordedBy: $recordedBy,
            recorderRole: $recorderRole,
            receivedAt: $receivedAt,
            edited: false,
            status: 'active',
            recordState: RecordState::Live,
            trashedAt: null,
            trashedBy: null,
            trashReason: null,
        );
    }

    /** Rebuild from a stored row. Records no transition. */
    public static function reconstitute(
        int $id,
        PaymentId $paymentId,
        string $studentId,
        string $feeType,
        ?string $schoolYear,
        PaymentMonths $months,
        Usd $amount,
        Usd $printedBalance,
        Currency $currency,
        PaymentMethod $method,
        string $reference,
        ?string $familyBatchId,
        Actor $recordedBy,
        ?RecorderRole $recorderRole,
        \DateTimeImmutable $receivedAt,
        bool $edited,
        string $status,
        RecordState $recordState,
        ?\DateTimeImmutable $trashedAt,
        ?string $trashedBy,
        ?string $trashReason,
    ): self {
        return new self(
            $id, $paymentId, $studentId, $feeType, $schoolYear, $months,
            $amount, $printedBalance, $currency, $method, $reference,
            $familyBatchId, $recordedBy, $recorderRole, $receivedAt, $edited,
            $status, $recordState, $trashedAt, $trashedBy, $trashReason,
        );
    }

    // ── transitions ──────────────────────────────────────────────────────────

    /**
     * Put the row in the bin. A REASON IS REQUIRED.
     *
     * The legacy stores one (`trash_reason`) and its bin screen shows it, which
     * is the whole point of a soft delete over a DELETE: *"Deleting a payment
     * now flips this flag and stores WHY, instead of dropping the row, so the
     * history survives and the reason can be shown in the bin."* A reason
     * nobody supplied makes the row indistinguishable from one that vanished.
     *
     * @throws FeeRuleViolation 409 when already binned, 422 without a reason
     */
    public function trash(\DateTimeImmutable $at, string $by, string $reason): void
    {
        if ($this->recordState === RecordState::Trashed) {
            throw FeeRuleViolation::conflict('Ce paiement est déjà dans la corbeille.');
        }

        if (trim($reason) === '') {
            throw FeeRuleViolation::invalid('Indiquez le motif de la suppression.');
        }

        $this->recordState = RecordState::Trashed;
        $this->trashedAt   = $at;
        $this->trashedBy   = mb_substr(trim($by), 0, 128) ?: null;
        $this->trashReason = trim($reason);
    }

    /**
     * Take it back out of the bin.
     *
     * The reason is KEPT, not cleared: that the row was once binned is part of
     * its history, and `record_state` says where it is now. Same decision as
     * `school.library`'s found-book transition, for the same reason.
     *
     * @throws FeeRuleViolation 409 unless it is in the bin
     */
    public function restore(): void
    {
        if ($this->recordState !== RecordState::Trashed) {
            throw FeeRuleViolation::conflict('Ce paiement n’est pas dans la corbeille.');
        }

        $this->recordState = RecordState::Live;
        $this->trashedAt   = null;
        $this->trashedBy   = null;
    }

    public function markEdited(): void
    {
        $this->edited = true;
    }

    // ── questions ────────────────────────────────────────────────────────────

    /**
     * Does this payment count towards money received?
     *
     * THE TWO LEGACY ANSWERS DIFFER, and this is the one that matters most
     * because it is the figure `school.expenses` gates spending on.
     *
     *   `exp_treasury()`       `status NOT IN ('deleted','cancelled')`
     *                          AND `record_state <> 'trashed'`
     *   `accounter_dash.php`   `status IS NULL OR status = 'active'`
     *                          AND `record_state <> 'trashed'`
     *                          AND the fee type is not flagged `is_individual`
     *
     * So an ARCHIVED payment counts for the treasury and not for the dashboard.
     * The treasury is right, and its docblock says why it was changed: *"One
     * school read as $58 collected against $99,038 actually taken in, which
     * silently refused every expense above fifty dollars."* Archiving files
     * away a past school year; it is not a reversal, and the money was still
     * received.
     *
     * The dashboard was never fixed, so the head teacher's "Total encaissé" and
     * the spending ceiling are different numbers on the same data. This port
     * has ONE answer — the treasury's — and
     * {@see tests/Integration/CollectedTotalTest} measures the gap on the same
     * rows.
     */
    public function countsAsCollected(): bool
    {
        return $this->recordState === RecordState::Live
            && ! in_array(strtolower(trim($this->status)), ['deleted', 'cancelled'], true);
    }

    public function isTrashed(): bool
    {
        return $this->recordState === RecordState::Trashed;
    }

    public function isArchived(): bool
    {
        return strtolower(trim($this->status)) === 'archived';
    }

    public function id(): ?int                        { return $this->id; }
    public function paymentId(): PaymentId            { return $this->paymentId; }
    public function studentId(): string               { return $this->studentId; }
    public function feeType(): string                 { return $this->feeType; }
    public function schoolYear(): ?string             { return $this->schoolYear; }
    public function months(): PaymentMonths           { return $this->months; }
    public function amount(): Usd                     { return $this->amount; }
    public function currency(): Currency              { return $this->currency; }
    public function method(): PaymentMethod           { return $this->method; }
    public function reference(): string               { return $this->reference; }
    public function familyBatchId(): ?string          { return $this->familyBatchId; }
    public function recordedBy(): Actor               { return $this->recordedBy; }
    public function recorderRole(): ?RecorderRole     { return $this->recorderRole; }
    public function receivedAt(): \DateTimeImmutable  { return $this->receivedAt; }
    public function wasEdited(): bool                 { return $this->edited; }
    public function status(): string                  { return $this->status; }
    public function recordState(): RecordState        { return $this->recordState; }
    public function trashedAt(): ?\DateTimeImmutable  { return $this->trashedAt; }
    public function trashedBy(): ?string              { return $this->trashedBy; }
    public function trashReason(): ?string            { return $this->trashReason; }

    /**
     * The balance that was PRINTED on the receipt. Not a live figure.
     *
     * Named at length on purpose. {@see Plugins\SchoolFees\Domain\Ledger
     * \PupilAccount::outstanding()} is what a pupil owes.
     */
    public function printedBalance(): Usd
    {
        return $this->printedBalance;
    }
}
