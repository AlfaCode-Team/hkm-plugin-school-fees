<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\ValueObjects;

use Plugins\SchoolFees\Domain\Math\Scaled;

/**
 * The canonical unit. `DECIMAL(15,8)`.
 *
 * Exact integer hundred-millionths. Every figure this module stores in dollars
 * is one — `payments.payment`, `payments.balance`, `class_fees.fee_usd`,
 * `class_type_fees.fee_usd`, `class_term_fees.fee_usd`,
 * `individual_fees.fee_usd`, `internat_fees.fee_usd` — and every total is one
 * too, because a total is a sum across currencies and nothing else can add a
 * CDF payment to a UGX one.
 *
 * EIGHT DECIMAL PLACES, NOT TWO, and that is the legacy's choice kept
 * deliberately. A single CDF at a rate of 2,800 is $0.00035714…; at two places
 * it is $0.00, so a school taking a thousand small cash payments in francs
 * would lose every one of them to rounding and its books would never balance.
 * `_bootstrap.php` widened `class_fees.fee_usd` from `DECIMAL(10,2)` for
 * exactly this, saying so: *"widen so USD derived from a CDF/UGX amount keeps
 * precision"*. Two places are for DISPLAY, which is what {@see __toString()}
 * does.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * NEVER `SUM()` A DOLLAR COLUMN IN SQL, AND THE LEGACY DOES IT FOUR WAYS.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * The same figure — total collected — is summed at four different precisions
 * in four files:
 *
 *   `accounter_dash.php:29`      SUM(CAST(payment AS DECIMAL(10,2)))
 *   `api/_expense_lib.php:124`   SUM(CAST(payment AS DECIMAL(18,4)))
 *   three other sites            SUM(payment)
 *   `bookstore/api/fees_list.php` CAST(payment AS DECIMAL(12,2)) > 0
 *
 * A `CAST` to `DECIMAL(10,2)` ROUNDS each row to the cent before adding it, so
 * the dashboard's total and the spending ceiling disagree by up to half a cent
 * per payment on identical data — and the ceiling is what decides whether a
 * dépense is allowed. {@see Plugins\SchoolFees\Infrastructure\Persistence
 * \PaymentRepository} returns rows and sums them HERE, in exact integers, at
 * the cost of one row per payment instead of one aggregate.
 *
 * It also matters on SQLite, where `DECIMAL` realises as `REAL`: a SQL `SUM`
 * there drifts, while MySQL's is exact — so the defect would be invisible in
 * production and only show up in the test suite, which is the wrong way round.
 *
 * NEGATIVE VALUES ARE LEGITIMATE here, unlike on a payment amount: a derived
 * balance goes negative when a parent overpays, and refusing to represent that
 * would make an overpayment unreportable. {@see Plugins\SchoolFees\Domain
 * \Ledger\PupilAccount} is where the sign carries meaning.
 */
final readonly class Usd
{
    public const SCALE = 8;

    private function __construct(public int $units) {}

    /** @throws \InvalidArgumentException */
    public static function of(string $decimal, string $what = 'Le montant'): self
    {
        return new self(Scaled::parse($decimal, self::SCALE, $what));
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /** Exact integer units. For a conversion result, never for parsed input. */
    public static function fromUnits(int $units): self
    {
        return new self($units);
    }

    /** Rebuild from a stored value. Never throws: a bad row stays readable. */
    public static function stored(?string $decimal): self
    {
        try {
            return new self(Scaled::parse((string) $decimal, self::SCALE));
        } catch (\InvalidArgumentException) {
            return new self(0);
        }
    }

    public function plus(self $other): self
    {
        return new self($this->units + $other->units);
    }

    public function minus(self $other): self
    {
        return new self($this->units - $other->units);
    }

    public function exceeds(self $other): bool
    {
        return $this->units > $other->units;
    }

    public function isZero(): bool
    {
        return $this->units === 0;
    }

    public function isNegative(): bool
    {
        return $this->units < 0;
    }

    public function isPositive(): bool
    {
        return $this->units > 0;
    }

    /**
     * Sum exactly, in PHP.
     *
     * NEVER `SUM(payment)` IN SQL — see the class docblock for the four
     * precisions the legacy uses for one figure. MySQL's SUM over DECIMAL is
     * exact, which is the trap: the defect is invisible in production and
     * visible only on SQLite, where DECIMAL realises as REAL, so it reads as a
     * test problem and gets worked around in the test.
     *
     * @param iterable<self> $amounts
     */
    public static function sum(iterable $amounts): self
    {
        $total = 0;

        foreach ($amounts as $amount) {
            $total += $amount->units;
        }

        return new self($total);
    }

    /** The exact string the DECIMAL(15,8) column stores. */
    public function toDecimal(): string
    {
        return Scaled::format($this->units, self::SCALE);
    }

    /** Two places, for a person: "1 250.00". */
    public function __toString(): string
    {
        return Scaled::human($this->units, self::SCALE);
    }
}
