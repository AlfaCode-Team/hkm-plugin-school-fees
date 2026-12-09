<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\API\DTO;

use Plugins\SchoolFees\Domain\Ledger\CollectedTotal;

/**
 * Total money received. The income half of `school.expenses`' spending ceiling.
 *
 * `excluded` is deliberately part of the answer. `exp_treasury()` catches its
 * own query failure and substitutes zero — *"treated as zero, which blocks
 * spending"* — so a read error and an empty till are the same number. Reporting
 * how many rows were excluded distinguishes "no money came in" from "every row
 * was binned", and a read that FAILS throws from the repository rather than
 * arriving here as a plausible zero.
 */
final readonly class CollectedTotalView
{
    private function __construct(
        /** Exact decimal, 8 places. */
        public string $collected,
        public int $payments,
        public int $excluded,
        public ?string $schoolYear,
    ) {}

    public static function from(CollectedTotal $total, ?string $schoolYear): self
    {
        return new self(
            $total->total->toDecimal(),
            $total->payments,
            $total->excluded,
            $schoolYear,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'collected'   => $this->collected,
            'payments'    => $this->payments,
            'excluded'    => $this->excluded,
            'school_year' => $this->schoolYear,
        ];
    }
}
