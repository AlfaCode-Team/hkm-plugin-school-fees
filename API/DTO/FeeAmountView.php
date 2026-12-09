<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\API\DTO;

use Plugins\SchoolFees\Domain\Fees\FeeOrigin;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;

/**
 * One resolved fee amount, and the rule that produced it.
 *
 * `origin` is the part the legacy cannot supply — both its resolvers return a
 * bare float — and it is what lets a figure be EXPLAINED. A parent disputing a
 * price, an accountant wondering why a pupil's minerval is different, and the
 * diagnostic page `acc_diag_frais.php` all want the same thing: which of the
 * six rungs answered. Without it, `acc_diag_frais.php` has to re-implement the
 * lookup in order to narrate it, which is a second copy of the rule.
 */
final readonly class FeeAmountView
{
    private function __construct(
        public string $studentId,
        public string $className,
        public string $feeType,
        public ?int $term,
        /** Exact decimal, 8 places. Never a float. */
        public string $amount,
        public string $origin,
        public string $originLabel,
        public string $billingCycle,
        /** How many times a year this fee is charged on the school calendar. */
        public int $occurrencesPerYear,
    ) {}

    public static function of(
        string $studentId,
        string $className,
        string $feeType,
        ?int $term,
        Usd $amount,
        FeeOrigin $origin,
        string $billingCycle,
        int $occurrencesPerYear,
    ): self {
        return new self(
            $studentId,
            $className,
            $feeType,
            $term,
            $amount->toDecimal(),
            $origin->value,
            $origin->label(),
            $billingCycle,
            $occurrencesPerYear,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'student_id'           => $this->studentId,
            'class_level'          => $this->className,
            'fee_type'             => $this->feeType,
            'term'                 => $this->term,
            'amount'               => $this->amount,
            'origin'               => $this->origin,
            'origin_label'         => $this->originLabel,
            'billing_cycle'        => $this->billingCycle,
            'occurrences_per_year' => $this->occurrencesPerYear,
        ];
    }
}
