<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\API\DTO;

use Plugins\SchoolFees\Domain\Entities\Payment;

/**
 * One journal row this module contributes, in primitives.
 *
 * NOT an `AccountingOhada\Domain\Journal\JournalEntry`. That is another
 * plugin's DOMAIN type, and a Domain type does not cross a module boundary —
 * so this carries the FACTS and the consumer's adapter builds the entry.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * IT CARRIES NO ACCOUNT CODES, AND THAT IS THE WHOLE POINT OF THE SPLIT.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * This module knows the fee LABEL ("Minerval", "Frais de développement") and
 * the means of payment ("mobile"). Turning a label into account 702 and a means
 * into account 551 is CLASSIFICATION, and `accounting.ohada` owns it — it has
 * the 42-account SYSCOHADA plan, the keyword rules in their load-bearing
 * declaration order, and the per-school override table. Putting even one
 * `'411'` in this file would be the start of the second copy, which is the
 * defect the inversion was done to remove.
 *
 * So a row says: on this date, this much was received, for this fee label, by
 * this means, from this pupil, under this receipt number. Everything an
 * accountant needs to post it, and nothing about how.
 */
final readonly class JournalRow
{
    private function __construct(
        /** Y-m-d. */
        public string $date,
        /** Exact decimal, 8 places. */
        public string $amount,
        /** The fee label, verbatim — `payments.motife`. */
        public string $feeType,
        /** cash | bank | mobile | cheque | other. */
        public string $method,
        public string $studentId,
        /** The receipt number, so an entry can be traced to its row. */
        public string $reference,
        /** The months the payment covered, for the narration. */
        public string $label,
    ) {}

    public static function fromPayment(Payment $payment): self
    {
        $months = $payment->months()->toArray();

        return new self(
            date: $payment->receivedAt()->format('Y-m-d'),
            amount: $payment->amount()->toDecimal(),
            feeType: $payment->feeType(),
            method: $payment->method()->value,
            studentId: $payment->studentId(),
            reference: $payment->paymentId()->value,
            label: $months === []
                ? $payment->feeType()
                : $payment->feeType() . ' — ' . count($months) . ' mois',
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'date'       => $this->date,
            'amount'     => $this->amount,
            'fee_type'   => $this->feeType,
            'method'     => $this->method,
            'student_id' => $this->studentId,
            'reference'  => $this->reference,
            'label'      => $this->label,
        ];
    }
}
