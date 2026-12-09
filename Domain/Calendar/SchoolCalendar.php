<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Calendar;

/**
 * The months a school bills, and how they split into terms.
 *
 * `[8, 9, 10, 11, 0, 1, 2, 3, 4, 5]` — September through June, zero-based, July
 * and August absent because the school does not bill them. The legacy declares
 * this list TWICE, once per language, and the two agree:
 *
 *   `_bootstrap.php:146`  `$SCHOOL_YEAR_MONTHS = [8,9,10,11,0,1,2,3,4,5];`
 *   `_ohada.php:442`      `ohadaMoisFactures()` returns the same literal.
 *
 * IT IS A SEQUENCE, NOT A SET. The order is what makes September the first
 * month of the year and June the last, which is what the term split slices and
 * what `monthsBilledBy()` counts. Sorting it — which looks like tidying, since
 * every other list of month indices in the module happens to be ascending —
 * would move the first term to January and put a four-month term in the middle
 * of the year.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE TERM SPLIT IS 4 + 3 + 3, AND THE REMAINDER ALL GOES TO THE FIRST TERM.
 * ──────────────────────────────────────────────────────────────────────────
 *
 *     $sizes = [intdiv($n, 3) + $n % 3, intdiv($n, 3), intdiv($n, 3)];
 *
 * Ten months → 4/3/3, which is the DRC pattern the schools follow. Eleven
 * months → 5/3/3, NOT 4/4/3. That matters because it is a different answer from
 * the obvious one, and the obvious one is what a reader "fixing" this would
 * write: spreading the remainder one term at a time is how most calendar code
 * balances buckets, and `school.curriculum` — which splits a term into teaching
 * phases — does exactly that. Here the whole remainder lands on the first term,
 * because the first term IS the long one.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * AN EMPTY CALENDAR CANNOT BE ASKED ABOUT IN THE LEGACY. MEASURED.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `ohadaTrimestres()` opens with what reads as a careful guard:
 *
 *     $cal = $calendrier ?: ohadaMoisFactures();
 *     $n   = count($cal);
 *     if ($n === 0) return [];
 *
 * `?:` tests FALSINESS, and an empty array is falsy. So passing `[]`
 * substitutes the standard September-to-June calendar, `$n` is 10, and the
 * `$n === 0` branch is UNREACHABLE — there is no argument for which it fires.
 * The browser reaches the same place by a different route, with an explicit
 * `.length` test and the calendar hard-coded as the fallback:
 *
 *     const cal = (Array.isArray(SCHOOL_YEAR_MONTHS) && SCHOOL_YEAR_MONTHS.length)
 *       ? SCHOOL_YEAR_MONTHS : [8, 9, 10, 11, 0, 1, 2, 3, 4, 5];
 *
 * A school that has configured no billed months is therefore billed on
 * September-to-June anyway, on both sides, with nothing said. This port returns
 * NO terms for an empty calendar: a school that bills no months has no terms,
 * and the alternative — billing it on a calendar nobody chose — is the more
 * expensive answer to get wrong. {@see tests/Unit/CalendarParityTest} pins the
 * measurement, including that the guard is dead code.
 *
 * For a non-empty calendar the two agree at every length from 1 to 12, which is
 * the same test.
 */
final readonly class SchoolCalendar
{
    /** September → June, zero-based month indices, IN ORDER. */
    public const DEFAULT_MONTHS = [8, 9, 10, 11, 0, 1, 2, 3, 4, 5];

    /** The number of terms the school year is divided into. */
    public const TERMS = 3;

    /** @param list<int> $months */
    private function __construct(public array $months) {}

    public static function standard(): self
    {
        return new self(self::DEFAULT_MONTHS);
    }

    /**
     * A school on its own calendar.
     *
     * Month indices are validated — 0..11 — and duplicates removed, because a
     * month billed twice would be billed twice. Order is PRESERVED as given:
     * the caller's sequence is the school year.
     *
     * @param  iterable<mixed> $months
     * @throws \InvalidArgumentException on a value that is not a month index
     */
    public static function of(iterable $months): self
    {
        $out = [];

        foreach ($months as $raw) {
            if (! is_int($raw) && ! (is_string($raw) && preg_match('/\A-?\d+\z/', $raw) === 1)) {
                throw new \InvalidArgumentException(
                    'Indice de mois invalide : ' . var_export($raw, true)
                    . '. Attendu un entier de 0 (janvier) à 11 (décembre).',
                );
            }

            $month = (int) $raw;

            if ($month < 0 || $month > 11) {
                throw new \InvalidArgumentException(
                    "Indice de mois hors calendrier : {$month}. Attendu 0 à 11.",
                );
            }

            if (! in_array($month, $out, true)) {
                $out[] = $month;
            }
        }

        return new self($out);
    }

    /** How many months the school bills in a year. */
    public function length(): int
    {
        return count($this->months);
    }

    /** Does the school bill this month at all? July and August normally not. */
    public function bills(int $month): bool
    {
        return in_array($month, $this->months, true);
    }

    /**
     * The terms, as lists of month indices, in calendar order.
     *
     * @return list<list<int>>
     */
    public function terms(): array
    {
        $n = $this->length();

        if ($n === 0) {
            return [];
        }

        if ($n < self::TERMS) {
            // Too short to split three ways: one term holding everything.
            return [$this->months];
        }

        $base      = intdiv($n, self::TERMS);
        $remainder = $n % self::TERMS;
        // THE WHOLE remainder on the first term. See the class docblock.
        $sizes     = [$base + $remainder, $base, $base];

        $out    = [];
        $offset = 0;

        foreach ($sizes as $size) {
            if ($size <= 0) {
                continue;
            }
            $out[]   = array_slice($this->months, $offset, $size);
            $offset += $size;
        }

        return $out;
    }

    /** How many terms this calendar actually produces. Normally three. */
    public function termCount(): int
    {
        return count($this->terms());
    }

    /**
     * The term a month belongs to, or null when the school does not bill it.
     *
     * RETURNS A {@see Term}, NOT AN INT, on purpose. The legacy's
     * `trimestreDuMois()` returns a 0-based rank, while
     * `class_term_fees.terme` and both fee resolvers are 1-BASED.
     * Every path from "which term is this month in?" to "what does that term
     * cost?" therefore has to add one, and getting it wrong returns the
     * four-month term's price for the three-month term — silently, with a
     * plausible figure. A type that knows its own base cannot be added to the
     * wrong one.
     */
    public function termOf(int $month): ?Term
    {
        foreach ($this->terms() as $rank => $term) {
            if (in_array($month, $term, true)) {
                return Term::fromRank($rank);
            }
        }

        return null;
    }

    /**
     * The months of one term. Empty for a term this calendar does not have.
     *
     * @return list<int>
     */
    public function monthsOf(Term $term): array
    {
        return $this->terms()[$term->rank()] ?? [];
    }

    /**
     * The month a per-term fee is billed on — the term's FIRST month.
     *
     * `ohadaMoisTrimestriels()`: *"A per-term fee posts once per term, exactly
     * as a one-off posts once per year."* Null for a term with no months, which
     * is only reachable on a calendar this port refuses to produce.
     */
    public function billingMonthOf(Term $term): ?int
    {
        return $this->monthsOf($term)[0] ?? null;
    }

    /**
     * The DISTINCT terms a set of months falls in, in calendar order.
     *
     * This is what makes a term deducible from `payments.months` alone — the
     * legacy's own point: *"aucune colonne à ajouter, et tout paiement déjà
     * enregistré se relit de la même façon."*
     *
     * @param  iterable<int> $months
     * @return list<Term>
     */
    public function termsCovering(iterable $months): array
    {
        $ranks = [];

        foreach ($months as $month) {
            $term = $this->termOf((int) $month);
            if ($term !== null && ! in_array($term->rank(), $ranks, true)) {
                $ranks[] = $term->rank();
            }
        }

        sort($ranks);

        return array_map(static fn (int $r): Term => Term::fromRank($r), $ranks);
    }
}
