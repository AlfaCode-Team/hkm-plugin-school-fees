<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\API\DTO;

use Plugins\SchoolFees\Domain\Entities\Payment;

/**
 * One payment, as it crosses the module boundary.
 *
 * `printed_balance` is named for what it is. {@see PupilAccountView
 * ::$outstanding} is what the pupil owes; this is the number on the slip.
 * Calling it `balance` here — which is the column's name — would invite exactly
 * the reading that put a client-supplied figure in the school's books.
 *
 * `display_amount` reconstructs the figure the accountant typed, by multiplying
 * the stored dollars back up at the rate of the day the payment was RECEIVED.
 * `addPayment.php` returns the same thing but computes it at TODAY's rate
 * (`$rateCDF` from `tauxDuJour($pdo, $school_id)` with no date), so reprinting
 * an old receipt after the rate moved shows a franc figure that was never
 * handed over. The amount in dollars is the fact; the franc figure is a
 * rendering of it, and it has to be rendered at the right date.
 */
final readonly class PaymentView
{
    private function __construct(
        public string $paymentId,
        public string $studentId,
        public string $feeType,
        public ?string $schoolYear,
        /** @var list<int> */
        public array $months,
        /** Exact decimal, 8 places, in USD. The fact. */
        public string $amount,
        /** Exact decimal, 8 places. The figure printed on the slip. */
        public string $printedBalance,
        public string $currency,
        /** The amount in `currency`, at the rate of the day it was received. */
        public ?string $displayAmount,
        public string $method,
        public string $reference,
        public ?string $familyBatchId,
        public string $recordedBy,
        public string $recordedByName,
        public ?string $recordedByRole,
        public string $receivedAt,
        public string $status,
        public string $recordState,
        public ?string $trashReason,
    ) {}

    public static function from(Payment $payment, ?string $displayAmount = null): self
    {
        return new self(
            paymentId: $payment->paymentId()->value,
            studentId: $payment->studentId(),
            feeType: $payment->feeType(),
            schoolYear: $payment->schoolYear(),
            months: $payment->months()->toArray(),
            amount: $payment->amount()->toDecimal(),
            printedBalance: $payment->printedBalance()->toDecimal(),
            currency: $payment->currency()->value,
            displayAmount: $displayAmount,
            method: $payment->method()->value,
            reference: $payment->reference(),
            familyBatchId: $payment->familyBatchId(),
            recordedBy: $payment->recordedBy()->id,
            recordedByName: $payment->recordedBy()->name,
            recordedByRole: $payment->recorderRole()?->value,
            receivedAt: $payment->receivedAt()->format('Y-m-d H:i:s'),
            status: $payment->status(),
            recordState: $payment->recordState()->value,
            trashReason: $payment->trashReason(),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'payment_id'       => $this->paymentId,
            'student_id'       => $this->studentId,
            'fee_type'         => $this->feeType,
            'school_year'      => $this->schoolYear,
            'months'           => $this->months,
            'amount'           => $this->amount,
            'printed_balance'  => $this->printedBalance,
            'currency'         => $this->currency,
            'display_amount'   => $this->displayAmount,
            'method'           => $this->method,
            'reference'        => $this->reference,
            'family_batch_id'  => $this->familyBatchId,
            'recorded_by'      => $this->recordedBy,
            'recorded_by_name' => $this->recordedByName,
            'recorded_by_role' => $this->recordedByRole,
            'received_at'      => $this->receivedAt,
            'status'           => $this->status,
            'record_state'     => $this->recordState,
            'trash_reason'     => $this->trashReason,
        ];
    }
}
