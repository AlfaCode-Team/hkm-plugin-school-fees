<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Fees;

use Plugins\SchoolFees\Domain\Calendar\Term;
use Plugins\SchoolFees\Domain\ValueObjects\DailyRate;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;

/**
 * ══════════════════════════════════════════════════════════════════════════
 *  THE ONE FEE RESOLVER.
 * ══════════════════════════════════════════════════════════════════════════
 *
 * What one fee costs, for one class, optionally for one pupil and one term.
 *
 * The legacy has TWO of these, in two languages, and both carry a docblock
 * saying they must not drift apart:
 *
 *   `obtenirFraisClasse()`  `accounter_dash.php:1045`  — JavaScript, the screen
 *       *"Same order as ohadaFrais() in _ohada.php, and it has to stay the same
 *       or the screen and the ledger will disagree."*
 *
 *   `ohadaFrais()`          `_ohada.php:343`           — PHP, the ledger
 *       *"une divergence ici ferait que les comptes ne correspondent pas aux
 *       soldes que le comptable voit à l'écran."*
 *
 * Two copies of a rule, each warning the reader about the other, is the defect
 * — not a safeguard against it. `PORT-PLAN.md` says so: *"That duplication is a
 * defect the port must remove, not reproduce: one FeeResolver in school.fees,
 * consumed by both the accountant screens and the OHADA ledger."* This is it.
 * The screens call it through `SchoolFeesContract`; the ledger gets its figures
 * through `school.fees`' `JournalSource` contribution, which calls the same
 * method with the same arguments.
 *
 * ══════════════════════════════════════════════════════════════════════════
 *  THE ORDER, AND WHY EVERY RUNG IS WHERE IT IS
 * ══════════════════════════════════════════════════════════════════════════
 *
 *   1. the PUPIL's own price            individual_fees      PRESENCE, 0 = exempt
 *   2. this class's per-term price       class_term_fees      when a term is asked
 *   3. `__global__`'s per-term price    class_term_fees
 *   4. this class's price for the type  class_type_fees      > 0
 *   5. `__global__`'s price for the type class_type_fees     > 0
 *   6. the boarding price               internat_fees        > 0
 *   7. nothing — zero
 *
 * Rung 1 is before everything, including the term rungs, and both legacy
 * versions say why in nearly the same words: *"a negotiated price is a price
 * for the year, not for one trimester."*
 *
 * Rung 1 tests PRESENCE. Rungs 2–3 test presence too (`isset`/`!== undefined`).
 * Rungs 4–6 test `> 0`. That is not an inconsistency to iron out — it is three
 * different meanings of zero, and flattening them bills a sponsored child the
 * full minerval. See the `individual_fees` migration.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE NATIVE/MIRROR INTERLEAVE AT RUNGS 4–5 IS SURPRISING, AND REPRODUCED.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * The JS version's loop body tries the native amount and THEN the USD mirror,
 * inside a loop over `[class, '__global__']`:
 *
 *     for (const key of [cl, '__global__']) {
 *       const usd = fraisEnUsd(fraisPourClasse(classTypeFeesNative, key)?.[type]);
 *       if (usd > 0) return usd;
 *       const parType = fraisPourClasse(classTypeFees, key);
 *       if (parType && parType[type] > 0) return parType[type];
 *     }
 *
 * So the real order is class-native, class-mirror, global-native, global-mirror
 * — and a `__global__` row with a live native amount LOSES to a class row
 * carrying only a stale mirror. That reads like an accident, and it is not
 * reproduced by accident: {@see FeePrice::usdAt()} collapses the native/mirror
 * choice into one answer per row, so a row is tried once and the class still
 * beats the global. Same outcome, with the per-row precedence stated where it
 * belongs instead of woven into a loop.
 *
 * ══════════════════════════════════════════════════════════════════════════
 *  WHAT THIS CLASS DOES NOT DECIDE
 * ══════════════════════════════════════════════════════════════════════════
 *
 * WHETHER A PUPIL MAY BE CHARGED A BOARDING FEE. Rung 6 prices boarding for a
 * class; it says nothing about who boards. The legacy is explicit — *"The price
 * is per class; WHO may be charged it is gated separately by estInterne()"* —
 * and `estInterne()` reads `school.boarding`'s data, which this module does not
 * own. A caller that resolves a boarding label for a day pupil gets a price,
 * and billing it is the caller's error. {@see Application/Services/FeeService}
 * is where the entitlement is required.
 *
 * WHICH RATE. Rungs 4–6 may need a native amount converted, and the right rate
 * depends on the question: a balance owed today uses today's; a receipt
 * reprinted for March uses March's. The rate is a parameter, never a clock.
 */
final readonly class FeeResolver
{
    public function __construct(
        private FeeTable $table,
        private DailyRate $rate,
    ) {}

    /**
     * The amount of ONE occurrence of one fee.
     *
     * @param string    $className  as the register spells it; matched loosely
     * @param string    $type       the fee LABEL — `payment_types.label` or a
     *                              boarding label, never an id
     * @param string    $studentId  '' to price the class rather than a pupil
     * @param Term|null $term       only meaningful for a per-term fee
     */
    public function resolve(
        string $className,
        string $type,
        string $studentId = '',
        ?Term $term = null,
    ): Usd {
        // ── 1. the pupil's own price ──────────────────────────────────────
        // PRESENCE, not value. A stored 0 is a bourse and returns here.
        if ($studentId !== '' && $this->table->hasIndividualFee($studentId, $type)) {
            return $this->table->individualFee($studentId, $type) ?? Usd::zero();
        }

        $class  = ClassKey::of($className);
        $global = ClassKey::of(ClassKey::GLOBAL);

        // ── 2–3. the per-term price ───────────────────────────────────────
        // `isset` in the legacy, so a stored 0 for a term is a price of zero
        // and stops the search. Unlike rungs 4–6. Reproduced.
        if ($term !== null) {
            foreach ([$class, $global] as $key) {
                $termly = $this->table->termFee($key, $type, $term);
                if ($termly !== null) {
                    return $termly;
                }
            }
        }

        // ── 4–5. the class's price for this type ──────────────────────────
        foreach ([$class, $global] as $key) {
            $price = $this->table->classTypeFee($key, $type);
            if ($price !== null && $price->isConfigured($this->rate)) {
                return $price->usdAt($this->rate);
            }
        }

        // ── 6. boarding ───────────────────────────────────────────────────
        // `?? bo['__global__']` in the legacy — the class row if there is one,
        // otherwise the global one, and NOT "the class row if it is positive".
        // A boarding row of zero for a class therefore shadows a positive
        // global row and the search ends at zero. Reproduced: a school that
        // zeroed one class's boarding fee meant to zero it.
        if ($this->table->isBoardingLabel($type)) {
            $price = $this->table->boardingFee($type, $class)
                ?? $this->table->boardingFee($type, $global);

            if ($price !== null && $price->isConfigured($this->rate)) {
                return $price->usdAt($this->rate);
            }
        }

        // ── 7. nothing is configured ──────────────────────────────────────
        return Usd::zero();
    }

    /**
     * The generic class fee — no type at all.
     *
     * The legacy's `obtenirFraisClasse(cl)` with `type` falsy takes a separate
     * branch over `class_fees`, and `ohadaFrais()` has no equivalent: the
     * ledger never asks this question. Kept because the payment dialog does,
     * when a school has configured one price per class and no types.
     */
    public function resolveClassFee(string $className): Usd
    {
        $class  = ClassKey::of($className);
        $global = ClassKey::of(ClassKey::GLOBAL);

        foreach ([$class, $global] as $key) {
            $price = $this->table->classFee($key);
            if ($price !== null && $price->isConfigured($this->rate)) {
                return $price->usdAt($this->rate);
            }
        }

        return Usd::zero();
    }

    /**
     * Which rung answered. For the diagnostic screens, and for explaining a
     * figure to a parent who disputes it.
     *
     * Deliberately a SECOND traversal rather than a tuple returned from
     * `resolve()`: the hot path — `ohadaEcritures()` prices every pupil × every
     * type × every month — must not allocate a result object per call, and a
     * resolver that returns different shapes to different callers is how the
     * two legacy copies started.
     */
    public function explain(
        string $className,
        string $type,
        string $studentId = '',
        ?Term $term = null,
    ): FeeOrigin {
        if ($studentId !== '' && $this->table->hasIndividualFee($studentId, $type)) {
            return FeeOrigin::Individual;
        }

        $class  = ClassKey::of($className);
        $global = ClassKey::of(ClassKey::GLOBAL);

        if ($term !== null) {
            if ($this->table->termFee($class, $type, $term) !== null) {
                return FeeOrigin::ClassTerm;
            }
            if ($this->table->termFee($global, $type, $term) !== null) {
                return FeeOrigin::GlobalTerm;
            }
        }

        $price = $this->table->classTypeFee($class, $type);
        if ($price !== null && $price->isConfigured($this->rate)) {
            return FeeOrigin::ClassType;
        }

        $price = $this->table->classTypeFee($global, $type);
        if ($price !== null && $price->isConfigured($this->rate)) {
            return FeeOrigin::GlobalType;
        }

        if ($this->table->isBoardingLabel($type)) {
            $price = $this->table->boardingFee($type, $class)
                ?? $this->table->boardingFee($type, $global);

            if ($price !== null && $price->isConfigured($this->rate)) {
                return FeeOrigin::Boarding;
            }
        }

        return FeeOrigin::Unconfigured;
    }

    /**
     * What a fee costs in total across a set of months.
     *
     * This is where {@see BillingCycle::occurrencesIn()} and the per-term
     * price meet, and the two interact in a way neither handles alone: a
     * TERMLY fee is charged once per distinct term, and each term may have its
     * OWN price. So the total is the sum over the terms touched, not the
     * occurrence count times one price — which is what multiplying would give,
     * and would charge the four-month term's rate for the three-month ones.
     *
     * The legacy cannot express this. `occurrencesFrais()` returns a count and
     * the caller multiplies, so a school with per-term prices gets the FIRST
     * term's price for every term it bills. Reproducing that would mean
     * shipping a known mispricing; the divergence is deliberate and
     * docs/PORT.md records it.
     *
     * @param iterable<int> $months
     */
    public function totalFor(
        string $className,
        string $type,
        iterable $months,
        \Plugins\SchoolFees\Domain\Calendar\SchoolCalendar $calendar,
        string $studentId = '',
    ): Usd {
        $list = [];
        foreach ($months as $month) {
            $list[] = (int) $month;
        }

        $cycle = $this->table->cycleOf($type);

        if ($cycle === BillingCycle::Termly) {
            $terms = $calendar->termsCovering($list);

            if ($terms === []) {
                // `|| 1` in the legacy: still one term's worth, and the first
                // term is the one the fee was configured against.
                return $this->resolve($className, $type, $studentId, Term::fromRank(0));
            }

            $total = Usd::zero();
            foreach ($terms as $term) {
                $total = $total->plus($this->resolve($className, $type, $studentId, $term));
            }

            return $total;
        }

        $occurrences = $cycle->occurrencesIn($list, $calendar);
        $one         = $this->resolve($className, $type, $studentId);
        $total       = Usd::zero();

        // Repeated addition of an exact integer, not multiplication by a float.
        for ($i = 0; $i < $occurrences; $i++) {
            $total = $total->plus($one);
        }

        return $total;
    }
}
