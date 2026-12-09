<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Calendar;

/**
 * One school term, carrying its own numbering base so the two in use cannot be
 * confused.
 *
 * THE PROBLEM THIS TYPE EXISTS TO MAKE IMPOSSIBLE. The legacy numbers terms two
 * ways, in code that calls across the boundary:
 *
 *   0-BASED   `trimestreDuMois(m)`        → `findIndex` over the term list
 *             `nomTrimestre(i)`           → labels `i === 0` as "1er trimestre"
 *             `moisDuTrimestre(i)`        → indexes the term array directly
 *             `ohadaTrimestres()`         → a 0-indexed list, in PHP
 *
 *   1-BASED   `class_term_fees.terme`     → stores 1, 2, 3
 *             `obtenirFraisClasse(cl, type, sid, terme)`
 *                                         → `[...][type][terme]`, straight in
 *             `ohadaFrais(..., ?int $terme)`
 *                                         → `isset($parClasse[$type][$terme])`
 *
 * There is NO month-to-term function on the PHP side at all — the ledger never
 * asks "which term is this month in?", it asks `ohadaMoisDuCycle()` which
 * months a cycle bills and posts on those. So the mix-up is reachable only
 * through the browser, which is also the only side that lets an accountant tick
 * individual months.
 *
 * So `obtenirFraisClasse(cl, type, sid, trimestreDuMois(m))` is wrong by one and
 * compiles, runs, and returns a price. For month 0 (January) it is worse than
 * wrong: `trimestreDuMois(0)` is 1, and passing 1 as a 1-based term asks for the
 * FIRST term — the four-month one — so January is billed at September's rate.
 * And because `class_term_fees` rows are optional, a school with no per-term
 * pricing never sees it: the lookup misses, both the right and the wrong term
 * fall through to the single class amount, and the bug waits for the first
 * school that charges by term.
 *
 * Nothing here is clever. The point is that `Term::fromRank(1)` and
 * `Term::fromNumber(1)` are different terms, and you cannot write either one by
 * accident while meaning the other.
 */
final readonly class Term
{
    private function __construct(
        /** 0-based: 0 is the first term. */
        private int $rank,
    ) {}

    /** From a 0-based rank — what `trimestreDuMois()` returns. */
    public static function fromRank(int $rank): self
    {
        if ($rank < 0) {
            throw new \InvalidArgumentException(
                "Rang de trimestre négatif : {$rank}.",
            );
        }

        return new self($rank);
    }

    /** From a 1-based number — what `class_term_fees.terme` stores. */
    public static function fromNumber(int $number): self
    {
        if ($number < 1) {
            throw new \InvalidArgumentException(
                "Numéro de trimestre invalide : {$number}. Les trimestres sont numérotés à partir de 1.",
            );
        }

        return new self($number - 1);
    }

    /**
     * A term number that came out of a stored row.
     *
     * Returns null rather than throwing for a value the column should not hold
     * — a `terme` of 0 or a negative — because one bad row must not make a
     * school's whole fee catalogue unreadable. The row is skipped; the lookup
     * then misses and falls through to the single class amount, which is what a
     * school with no per-term pricing gets anyway.
     */
    public static function storedNumber(mixed $raw): ?self
    {
        if (! is_int($raw) && ! (is_string($raw) && preg_match('/\A\d+\z/', $raw) === 1)) {
            return null;
        }

        $number = (int) $raw;

        return $number >= 1 ? new self($number - 1) : null;
    }

    /** 0-based. For indexing a term list. */
    public function rank(): int
    {
        return $this->rank;
    }

    /** 1-based. For `class_term_fees.terme`. */
    public function number(): int
    {
        return $this->rank + 1;
    }

    /** `nomTrimestre()` byte for byte: "1er trimestre", "2e trimestre", … */
    public function label(): string
    {
        return ($this->rank === 0 ? '1er' : ($this->rank + 1) . 'e') . ' trimestre';
    }

    public function equals(self $other): bool
    {
        return $this->rank === $other->rank;
    }
}
