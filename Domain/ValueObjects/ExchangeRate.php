<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\ValueObjects;

use Plugins\SchoolFees\Domain\Math\Exact;
use Plugins\SchoolFees\Domain\Math\Scaled;

/**
 * How many units of a currency make one US dollar. `DECIMAL(12,4)`.
 *
 * `exchange_rates_daily.rate_cdf` / `rate_ugx`, which the accountant sets when
 * they open the day's till. {@see DailyRate} is the pair for one day, with its
 * provenance.
 *
 * TWO DIRECTIONS, AND THEY ARE USED FOR DIFFERENT DATES.
 *
 *   {@see toUsd()}   a franc PRICE becomes a dollar figure, at TODAY's rate,
 *                    because a price configured as 40 000 CDF is 40 000 CDF
 *                    whatever the dollar does.
 *   {@see fromUsd()} a stored dollar PAYMENT becomes the franc figure that was
 *                    handed over, at the rate of the day it was RECEIVED,
 *                    because that transaction is finished. The legacy says why:
 *                    *"Un paiement est stocké en USD, converti au taux du jour
 *                    où il a été reçu. Changer le taux demain ne le modifie
 *                    pas — et ne doit pas le modifier."*
 *
 * WHICH DAY'S RATE IS NOT THIS OBJECT'S DECISION. It holds a rate; the caller
 * chose which one. That separation is the whole reason a receipt can be
 * reprinted correctly — `addPayment.php` computes its `display_payment` at
 * today's rate with no date, so a March receipt reprinted in November shows a
 * franc figure nobody ever paid.
 */
final readonly class ExchangeRate
{
    public const SCALE = 4;

    /**
     * The fallbacks the whole legacy module shares — `tauxDefauts()` in
     * `_rates_lib.php` returns `['CDF' => 2800.0, 'UGX' => 3700.0]`, and
     * `addPayment.php` repeats the two literals inline. They are not a guess:
     * they are what every screen falls back to, so a port that invented its own
     * would price a fee differently from the receipt printed for it.
     *
     * Reaching them means the school has NEVER set a rate, and
     * {@see Provenance::Default} says so — the legacy returns them
     * indistinguishably from a rate somebody chose.
     */
    public const FALLBACK = ['USD' => '1.0000', 'CDF' => '2800.0000', 'UGX' => '3700.0000'];

    private function __construct(
        public int $units,
        public Currency $currency,
    ) {}

    /** @throws \InvalidArgumentException on a non-positive or unreadable rate */
    public static function of(string $decimal, Currency $currency): self
    {
        $units = Scaled::parse($decimal, self::SCALE, 'Le taux de change');

        if ($units <= 0) {
            // A zero rate is the legacy's own guard — `if ((float)$r['rate_cdf']
            // > 0)` in `tauxHerite()` — and it matters: dividing by it is how a
            // franc-priced fee would resolve to nothing at all, which the
            // resolver would then read as "not configured" and skip.
            throw new \InvalidArgumentException(
                'Le taux de change doit être supérieur à zéro.',
            );
        }

        return new self($units, $currency);
    }

    public static function parity(): self
    {
        return new self(10_000, Currency::USD);
    }

    /**
     * Convert an amount to the canonical unit.
     *
     *   usd = amount / rate
     *   usd_units = amount_units × 10^8 / rate_units
     *
     * Rounded half-up at the eighth place, which is what the column itself
     * would do to the same value.
     *
     * @throws \LogicException  if the amount is not in this rate's currency
     * @throws \ArithmeticError if the result does not fit the column
     */
    public function toUsd(Money $amount): Usd
    {
        if ($amount->currency !== $this->currency) {
            throw new \LogicException(
                "A {$this->currency->value} rate cannot convert {$amount->currency->value}.",
            );
        }

        $negative = $amount->units < 0;
        $units    = Exact::mulDivRound(
            $negative ? -$amount->units : $amount->units,
            100_000_000,
            $this->units,
        );

        return Usd::fromUnits($negative ? -$units : $units);
    }

    /**
     * Convert a dollar amount back to the currency it was handed over in.
     *
     *   native = usd × rate
     *   native_units = usd_units × rate_units / 10^8
     *
     * THE RECEIPT-REPRINT DIRECTION, and the reason it has to exist at all:
     * `payments` stores only the dollar figure and the currency, so the
     * 40 000 CDF a parent actually handed over is not in the row — it is
     * reconstructed. Reconstructing it at TODAY's rate, which
     * `addPayment.php` does (`display_payment` from `tauxDuJour($pdo, $sid)`
     * with no date), prints a franc figure nobody ever paid. The caller
     * therefore passes the rate of the day the payment was RECEIVED.
     *
     * The intermediate product overflows a 64-bit int — a dollar amount at
     * scale 8 is up to ~10^15 units and a rate at scale 4 up to ~10^8, so the
     * product reaches ~10^23 against a PHP_INT_MAX of ~9.2×10^18. {@see
     * Exact::mulDivRound()} is built to carry it without a float and without
     * bcmath.
     *
     * @throws \LogicException  if the target currency is not this rate's
     * @throws \ArithmeticError if the result does not fit the column
     */
    public function fromUsd(Usd $amount): Money
    {
        if ($this->currency === Currency::USD) {
            // Parity. Scale 8 down to scale 4, rounded — a dollar amount with
            // more than four places cannot be rendered as a native figure,
            // which is only reachable for an amount that was never native.
            return Money::stored(
                Scaled::format(Exact::mulDivRound($amount->units, 1, 10_000), Money::SCALE),
                Currency::USD,
            );
        }

        $negative = $amount->units < 0;
        $units    = Exact::mulDivRound(
            $negative ? -$amount->units : $amount->units,
            $this->units,
            100_000_000,
        );

        return Money::stored(
            Scaled::format($negative ? -$units : $units, Money::SCALE),
            $this->currency,
        );
    }

    public function toDecimal(): string
    {
        return Scaled::format($this->units, self::SCALE);
    }

    public function __toString(): string
    {
        return Scaled::human($this->units, self::SCALE) . ' ' . $this->currency->value . '/USD';
    }
}
