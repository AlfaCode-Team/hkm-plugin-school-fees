<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\API\DTO;

use Plugins\SchoolFees\Domain\Fees\FeePrice;
use Plugins\SchoolFees\Domain\ValueObjects\DailyRate;

/**
 * One class × fee-type price, as configured — rungs 4 and 5 of the resolver.
 *
 * `native_*` is what the accountant typed, when there is one. `amount_usd` is
 * `FeePrice::usdAt()` at the rate in force today: the SAME call the resolver
 * makes for this row, so the grid and a price check on the same class agree by
 * construction. `mirror_stale` says the stored USD mirror has drifted from the
 * native amount — informational only, because the native figure is what
 * prices a fee and the mirror is never read for it.
 *
 * `class_level` is passed through verbatim. The sentinel `__global__` is a
 * storage key, and the page is the one place that words it for a person.
 */
final readonly class FeeScheduleRowView
{
    private function __construct(
        public string $classLevel,
        public string $paymentType,
        public ?string $nativeAmount,
        public ?string $nativeCurrency,
        public string $amountUsd,
        public bool $configured,
        public bool $mirrorStale,
    ) {}

    public static function of(string $classLevel, string $paymentType, FeePrice $price, DailyRate $rate): self
    {
        return new self(
            classLevel: $classLevel,
            paymentType: $paymentType,
            nativeAmount: $price->native?->toDecimal(),
            nativeCurrency: $price->native?->currency->value,
            amountUsd: $price->usdAt($rate)->toDecimal(),
            configured: $price->isConfigured($rate),
            mirrorStale: $price->mirrorIsStale($rate),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'class_level'     => $this->classLevel,
            'payment_type'    => $this->paymentType,
            'native_amount'   => $this->nativeAmount,
            'native_currency' => $this->nativeCurrency,
            'amount_usd'      => $this->amountUsd,
            'configured'      => $this->configured,
            'mirror_stale'    => $this->mirrorStale,
        ];
    }
}
