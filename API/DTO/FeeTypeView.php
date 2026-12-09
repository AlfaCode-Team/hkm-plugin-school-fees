<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\API\DTO;

/** One fee type from `payment_types`, as the fee-configuration screen lists it. */
final readonly class FeeTypeView
{
    private function __construct(
        public string $label,
        public string $billingCycle,
        public bool $individual,
        public bool $isDefault,
    ) {}

    public static function of(string $label, string $billingCycle, bool $individual, bool $isDefault): self
    {
        return new self($label, $billingCycle, $individual, $isDefault);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'label'         => $this->label,
            'billing_cycle' => $this->billingCycle,
            'individual'    => $this->individual,
            'is_default'    => $this->isDefault,
        ];
    }
}
