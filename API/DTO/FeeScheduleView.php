<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\API\DTO;

use Plugins\SchoolFees\Domain\ValueObjects\DailyRate;

/**
 * The fee configuration the four-level precedence is built from: the fee types,
 * the class × type prices, and the rate those USD figures were converted at.
 *
 * The rate is carried so the screen can say WHICH rate a USD figure assumed.
 * `provenance` distinguishes a rate typed for the day, one carried forward from
 * an earlier day, and the flagged constants used when nobody has ever set one.
 */
final readonly class FeeScheduleView
{
    /**
     * @param list<FeeTypeView>        $feeTypes
     * @param list<FeeScheduleRowView> $rows
     */
    private function __construct(
        public DailyRate $rate,
        public array $feeTypes,
        public array $rows,
    ) {}

    /**
     * @param list<FeeTypeView>        $feeTypes
     * @param list<FeeScheduleRowView> $rows
     */
    public static function of(DailyRate $rate, array $feeTypes, array $rows): self
    {
        return new self($rate, $feeTypes, $rows);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'as_of' => $this->rate->date,
            'rate'  => [
                'date'       => $this->rate->date,
                'cdf'        => $this->rate->cdf->toDecimal(),
                'ugx'        => $this->rate->ugx->toDecimal(),
                'provenance' => $this->rate->provenance->value,
                'source'     => $this->rate->source,
            ],
            'fee_types' => array_map(static fn (FeeTypeView $t): array => $t->toArray(), $this->feeTypes),
            'rows'      => array_map(static fn (FeeScheduleRowView $r): array => $r->toArray(), $this->rows),
        ];
    }
}
