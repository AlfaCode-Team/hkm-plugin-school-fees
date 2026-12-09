<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\ValueObjects;

use Plugins\SchoolFees\Domain\Math\Scaled;

/**
 * An amount in the currency it was handed over in. `DECIMAL(18,4)`.
 *
 * Exact integer ten-thousandths, never a float. Arithmetic between two Money
 * values REQUIRES the same currency — there is no implicit conversion,
 * because the rate that would do it is a fact about a DATE and this object
 * carries none.
 *
 * `class_fees.fee_amount`, `class_type_fees.fee_amount`,
 * `internat_fees.fee_amount` — what the accountant typed, beside the currency
 * they typed it in. NOT a column on `payments`: a payment stores only its USD
 * figure and the currency it arrived in, so the native amount is reconstructed
 * by multiplying back up at the rate of the day. {@see DailyRate}.
 *
 * SEPARATE FROM {@see Usd} ON PURPOSE. Both are money and both are exact
 * integers, so one class with a scale parameter would be shorter. Two classes
 * make `$fee->amount()->minus($paidInUsd)` a type error instead of a
 * plausible-looking subtraction of hundred-millionths from ten-thousandths —
 * the specific mistake this module is most exposed to, since three fee tables
 * store both figures in columns whose names differ by a suffix (`fee_amount`
 * / `fee_usd`) and the resolver reads one or the other depending on a rung.
 */
final readonly class Money
{
    public const SCALE = 4;

    private function __construct(
        public int $units,
        public Currency $currency,
    ) {}

    /** @throws \InvalidArgumentException */
    public static function of(string $decimal, Currency $currency, string $what = 'Le montant'): self
    {
        return new self(Scaled::parse($decimal, self::SCALE, $what), $currency);
    }

    public static function zero(Currency $currency): self
    {
        return new self(0, $currency);
    }

    /** Rebuild from a stored value. Never throws: a bad row stays readable. */
    public static function stored(?string $decimal, Currency $currency): self
    {
        try {
            return new self(Scaled::parse((string) $decimal, self::SCALE), $currency);
        } catch (\InvalidArgumentException) {
            return new self(0, $currency);
        }
    }

    /** @throws \LogicException on a currency mismatch */
    public function minus(self $other): self
    {
        $this->sameCurrency($other);

        return new self($this->units - $other->units, $this->currency);
    }

    /** @throws \LogicException on a currency mismatch */
    public function plus(self $other): self
    {
        $this->sameCurrency($other);

        return new self($this->units + $other->units, $this->currency);
    }

    /** @throws \LogicException on a currency mismatch */
    public function exceeds(self $other): bool
    {
        $this->sameCurrency($other);

        return $this->units > $other->units;
    }

    public function isZero(): bool
    {
        return $this->units === 0;
    }

    public function isPositive(): bool
    {
        return $this->units > 0;
    }

    public function isNegative(): bool
    {
        return $this->units < 0;
    }

    /** The exact string the DECIMAL(18,4) column stores. */
    public function toDecimal(): string
    {
        return Scaled::format($this->units, self::SCALE);
    }

    /** For a refusal message a person has to act on: "1 250.00 CDF". */
    public function __toString(): string
    {
        return Scaled::human($this->units, self::SCALE) . ' ' . $this->currency->value;
    }

    /** @throws \LogicException */
    private function sameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            // A LogicException, not a domain refusal: the caller reached a
            // point it should not have been able to reach. Every path that
            // mixes currencies is supposed to have refused earlier, with a
            // message naming the currency the operator must use.
            throw new \LogicException(
                "Cannot combine {$this->currency->value} with {$other->currency->value}.",
            );
        }
    }
}
