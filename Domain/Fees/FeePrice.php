<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Fees;

use Plugins\SchoolFees\Domain\ValueObjects\Currency;
use Plugins\SchoolFees\Domain\ValueObjects\DailyRate;
use Plugins\SchoolFees\Domain\ValueObjects\Money;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;

/**
 * One configured price: what the accountant typed, and the USD mirror derived
 * from it.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE MIRROR IS THE WHOLE PROBLEM, AND BOTH LEGACY READERS SOLVE IT
 * DIFFERENTLY.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `class_fees`, `class_type_fees` and `internat_fees` each carry a triplet:
 * `fee_amount` + `fee_currency` (what was decided — 40 000 CDF) and `fee_usd`
 * (its dollar equivalent). The dollar figure is DERIVED, and recomputed by
 * `fraisResynchroniser()` in `_rates_lib.php` whenever the daily rate is set:
 *
 *     UPDATE `<table>` SET fee_usd = fee_amount / :taux
 *      WHERE fee_currency = :dev AND fee_amount > 0
 *
 * The legacy's reason for the mirror is good: twenty screens read `fee_usd`, so
 * recomputing it in one place makes all twenty right at once, instead of twenty
 * chances to miss one.
 *
 * But it is only refreshed when a HUMAN opens the till and sets a rate, and the
 * two resolvers disagree about what to do in between:
 *
 *   `obtenirFraisClasse()` (JS, the SCREEN)
 *       reads `fee_amount`/`fee_currency` and divides by TODAY's rate.
 *       A 40 000 CDF fee is always 40 000 CDF.
 *
 *   `ohadaFrais()` (PHP, the LEDGER)
 *       reads `fee_usd` and nothing else — `ohadaChargerFrais()` does not even
 *       SELECT the native columns.
 *       A 40 000 CDF fee is whatever it was worth when the rate was last set.
 *
 * On any day nobody opened the till, those are different prices for the same
 * fee. Both files carry a docblock swearing the two must agree —
 * `obtenirFraisClasse()`: *"it has to stay the same or the screen and the
 * ledger will disagree"*; `ohadaFrais()`'s table comment: *"une divergence ici
 * ferait que les comptes ne correspondent pas aux soldes que le comptable voit
 * à l'écran."* They disagree anyway, and not because the ORDER drifted — which
 * is what both warnings are about — but because one of them reads a column the
 * other does not.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THIS PORT TAKES THE NATIVE AMOUNT AS AUTHORITATIVE. ONE ANSWER, STATED.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `usdAt()` converts the native amount at the rate it is given, and the stored
 * mirror is used only when there is no native amount to convert — a row written
 * before the multi-currency columns existed, or one in a table that never got
 * them (`class_term_fees`, `individual_fees`; see their migrations).
 *
 * The screen's answer wins because a price is a decision: a school that set
 * boarding at 40 000 CDF did not agree to a figure that drifts with the dollar.
 * It also makes the mirror what it claims to be — derived — so a stale
 * `fee_usd` can no longer change anybody's balance, and `fraisResynchroniser()`
 * stops being load-bearing.
 *
 * WHICH RATE, though, is the caller's decision and not this class's, because
 * the answer differs by question: a balance owed TODAY uses today's rate, while
 * a receipt reprinted for March uses March's. `usdAt()` therefore takes the
 * rate rather than reaching for a clock.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * `0` HERE IS "NOT CONFIGURED", NOT "FREE". Both resolvers test `> 0` at every
 * class-level step, so a class price of zero falls through to `__global__` and
 * then to nothing. Only `individual_fees` reads zero as an exemption, and only
 * because that step tests PRESENCE instead. {@see isConfigured()} is the test,
 * named, so a reader cannot mistake which rule they are applying.
 */
final readonly class FeePrice
{
    private function __construct(
        /** What the accountant typed. Null for a row with no native columns. */
        public ?Money $native,
        /** The stored `fee_usd` mirror. Always present; may be stale. */
        public Usd $mirror,
    ) {}

    /**
     * A price read from a row that carries the full triplet.
     *
     * A native amount of exactly zero is treated as ABSENT rather than as a
     * zero price, because `fraisResynchroniser()` skips `fee_amount = 0` rows
     * — *"0 UGX valent 0 USD quel que soit le taux"* — so a zero native amount
     * never had a mirror derived from it and cannot be distinguished from a row
     * that was never given one. Falling back to the mirror is what both
     * resolvers already do: `if (usd > 0)` on the native, then the USD map.
     */
    public static function fromRow(?string $amount, ?string $currency, ?string $usd): self
    {
        $native = null;

        if ($amount !== null && $amount !== '') {
            $candidate = Money::stored($amount, Currency::stored($currency));
            if ($candidate->isPositive()) {
                $native = $candidate;
            }
        }

        return new self($native, Usd::stored($usd));
    }

    /** A price that only ever had a dollar figure. */
    public static function dollarsOnly(?string $usd): self
    {
        return new self(null, Usd::stored($usd));
    }

    /** A price stated in dollars, for a caller building one rather than reading it. */
    public static function usd(Usd $amount): self
    {
        return new self(null, $amount);
    }

    /** A price stated in the school's own currency. */
    public static function in(Money $amount, DailyRate $rate): self
    {
        return new self($amount, $rate->toUsd($amount));
    }

    /**
     * The dollar value of this price at a given rate.
     *
     * The native amount when there is one — so 40 000 CDF stays 40 000 CDF —
     * and the stored mirror otherwise.
     */
    public function usdAt(DailyRate $rate): Usd
    {
        return $this->native !== null
            ? $rate->toUsd($this->native)
            : $this->mirror;
    }

    /**
     * Is there a price here at all?
     *
     * TRUE only for a POSITIVE amount, which is the `> 0` test both resolvers
     * apply at every class-level step. A row holding zero is configuration
     * that says nothing, and the resolver must keep looking.
     */
    public function isConfigured(DailyRate $rate): bool
    {
        return $this->usdAt($rate)->isPositive();
    }

    /** The currency the price was decided in. USD when only a mirror survives. */
    public function currency(): Currency
    {
        return $this->native?->currency ?? Currency::USD;
    }

    /**
     * Has the stored mirror drifted from the native amount at this rate?
     *
     * Not used to decide anything — `usdAt()` already ignores the mirror when
     * there is a native amount. It is here so the module can SAY so: a stale
     * mirror means the ledger and the screen quoted different prices for this
     * fee until the rate was next set, and a school reconciling its books
     * against old OHADA statements needs to know which fees were affected.
     */
    public function mirrorIsStale(DailyRate $rate): bool
    {
        return $this->native !== null
            && $this->mirror->toDecimal() !== $rate->toUsd($this->native)->toDecimal();
    }
}
