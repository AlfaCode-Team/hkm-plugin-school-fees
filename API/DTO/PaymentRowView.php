<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\API\DTO;

use Plugins\SchoolFees\Domain\Entities\Payment;

/**
 * One line of the payments ledger, as the accountant's list shows it.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * WHAT IS LEFT OUT, AND WHY
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `printed_balance` is NOT here. It is the figure on a slip, frozen at the
 * moment of payment, and a list column labelled "balance" invites the reading
 * {@see PaymentView} warns against: that it is what the pupil owes today. The
 * owed figure is `school.fees` account view, not a column.
 *
 * `trash_reason` and `recorded_by` are not here either. The reason is a note a
 * member of staff typed about a payment; the recorder's id is a login handle.
 * Neither helps someone scanning the day's receipts, and both stay behind the
 * single-payment read.
 *
 * `amount` is the stored USD fact, exact to 8 places. The currency the
 * accountant used travels beside it; no converted figure is computed here,
 * because converting a receipt is a rendering that must use the rate of the
 * day it was received — {@see PaymentView::$displayAmount} is where that lives.
 */
final readonly class PaymentRowView
{
    private function __construct(
        public string $paymentId,
        public string $studentId,
        public string $feeType,
        public ?string $schoolYear,
        public string $amount,
        public string $currency,
        public string $method,
        public string $reference,
        public string $receivedAt,
        public string $status,
        public string $recordState,
        public string $recordedByName,
    ) {}

    public static function from(Payment $payment): self
    {
        return new self(
            paymentId: $payment->paymentId()->value,
            studentId: $payment->studentId(),
            feeType: $payment->feeType(),
            schoolYear: $payment->schoolYear(),
            amount: $payment->amount()->toDecimal(),
            currency: $payment->currency()->value,
            method: $payment->method()->value,
            reference: $payment->reference(),
            receivedAt: $payment->receivedAt()->format('Y-m-d H:i:s'),
            status: $payment->status(),
            recordState: $payment->recordState()->value,
            recordedByName: $payment->recordedBy()->name,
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
            'amount'           => $this->amount,
            'currency'         => $this->currency,
            'method'           => $this->method,
            'reference'        => $this->reference,
            'received_at'      => $this->receivedAt,
            'status'           => $this->status,
            'record_state'     => $this->recordState,
            'recorded_by_name' => $this->recordedByName,
        ];
    }
}
