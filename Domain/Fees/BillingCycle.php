<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Fees;

use Plugins\SchoolFees\Domain\Calendar\SchoolCalendar;

/**
 * How often a fee is charged. `ENUM('mensuel','unique','trimestriel')`.
 *
 * `payment_types.billing_cycle` and `internat_fees.billing_cycle`, and the
 * default on both is `mensuel` — which the legacy chose deliberately and
 * explains: *"that is what every existing fee has always been treated as, so
 * adding this column changes no balance anywhere."* The consequence is worth
 * stating next to the enum: a school that has not reclassified its one-off
 * fees bills every one of them TEN TIMES, because `mensuel` × a ten-month
 * calendar is ten occurrences. The default is right for a migration and wrong
 * for a uniform, and only the school can tell which is which.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * COUNTING OCCURRENCES IS WHERE THE $20 UNIFORM BECAME $200.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `occurrencesFrais()` in `_footer.php` carries the scar:
 *
 *   *"For a per-term fee this is the number of DISTINCT TERMS those months fall
 *   in, not the number of months: ticking September, October and November is
 *   still one term and must be charged once. Counting months there would triple
 *   the bill, which is the same class of error that made a $20 uniforme read as
 *   $200."*
 *
 * So the three cycles count three different things from the same input:
 *
 *   unique       → 1, always. The month list is irrelevant.
 *   trimestriel  → the number of DISTINCT TERMS the months touch.
 *   mensuel      → the number of months.
 *
 * And a month the calendar does not bill contributes nothing to the term count
 * — `trimestreDuMois()` returns -1 and the legacy filters it — but DOES count
 * for a monthly fee, because `liste.length` is taken before any filtering. July
 * is not in the school year, yet ticking July bills one month of minerval.
 * {@see occurrencesIn()} reproduces that asymmetry and names it.
 */
enum BillingCycle: string
{
    case Monthly = 'mensuel';
    case Once    = 'unique';
    case Termly  = 'trimestriel';

    /**
     * `cycleFrais()` byte for byte, including its silent default.
     *
     * The legacy normalises ANY unrecognised value to `mensuel`:
     *
     *     const c = PAYMENT_CYCLES[type];
     *     return (c === 'unique' || c === 'trimestriel') ? c : 'mensuel';
     *
     * which also covers the case the lookup MISSES — a fee type absent from
     * `payment_types` is monthly. That is kept, because it is load-bearing for
     * boarding labels: they are not in `payment_types` at all (they have their
     * own catalogue), so `cycleFrais()` reports `mensuel` for every one of
     * them whatever `internat_fees.billing_cycle` says. {@see
     * FeeTable::cycleOf()} is where that is corrected, and the correction is a
     * named divergence rather than a quiet fix.
     */
    public static function stored(?string $raw): self
    {
        return self::tryFrom(strtolower(trim((string) $raw))) ?? self::Monthly;
    }

    /**
     * How many times this fee is billed across a set of months.
     *
     * @param iterable<int> $months month indices, 0 = January
     */
    public function occurrencesIn(iterable $months, SchoolCalendar $calendar): int
    {
        $list = [];
        foreach ($months as $month) {
            $list[] = (int) $month;
        }

        return match ($this) {
            // A one-off is one, whatever was ticked. Not `max(1, count())`:
            // the fee is for the year, so ticking four months is four months'
            // worth of ONE charge.
            self::Once    => 1,
            // DISTINCT TERMS. `|| 1` in the legacy, reproduced: an empty or
            // wholly-unbilled month list still charges one term rather than
            // nothing, because the accountant asked for this fee.
            self::Termly  => max(1, count($calendar->termsCovering($list))),
            // Months, UNFILTERED — a month outside the school year still
            // counts here even though it counts for nothing above. The legacy
            // takes `liste.length` before consulting the calendar, and the
            // asymmetry is preserved rather than tidied: changing it would
            // change what a pupil who paid for July owes.
            self::Monthly => count($list),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'Mensuel',
            self::Once    => 'Une seule fois',
            self::Termly  => 'Par trimestre',
        };
    }

    /** Does the amount depend on WHICH term, so `class_term_fees` applies? */
    public function isTermly(): bool
    {
        return $this === self::Termly;
    }
}
