<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Math;

/**
 * Exact integer mul-div, with no intermediate overflow and no float anywhere.
 *
 * WHY THIS FILE EXISTS. Every amount in this module is an integer count of a
 * decimal column's smallest unit — ten-thousandths for `DECIMAL(18,4)`,
 * hundred-millionths for `DECIMAL(15,8)`, ten-thousandths again for a
 * `DECIMAL(12,4)` rate. Converting between them means computing `a * b / d`.
 * The result fits comfortably in a 64-bit integer; the PRODUCT routinely does
 * not.
 *
 * A realistic case from this module: reprinting a receipt for a school fee of
 * 10,000,000 CDF. The stored dollar figure is 3,571.42857143
 * (a ≈ 3.57 × 10^11 in hundred-millionths) and the rate is 2,800.0000
 * (b = 2.8 × 10^7 in ten-thousandths), giving a product near 10^19 — past
 * PHP_INT_MAX at 9.22 × 10^18. It silently becomes a float and loses the last
 * digits, on money, and only for large sums, so small test values would never
 * show it.
 *
 * NOT bcmath or gmp. Both are present on this machine but neither is a
 * declared requirement of this plugin, and a money calculation that is exact
 * on the developer's laptop and approximate on a school's shared host is worse
 * than one that is merely slower. The tests use bcmath as an ORACLE — it is
 * the independent implementation the differential run is diffed against — but
 * nothing in the shipped path calls it.
 *
 * NO FLOATS. Not for the intermediate, not for the rounding decision. The
 * halving loop in {@see mulDiv()} keeps every intermediate strictly below
 * `3 * $d`, which the guard bounds, so the whole computation stays in integers.
 */
final class Exact
{
    private function __construct() {}

    /**
     * floor($a * $b / $d), exactly.
     *
     * @throws \ArithmeticError on a non-positive divisor, a negative operand,
     *                          a divisor too large to compute with, or a result
     *                          that does not fit in an integer.
     */
    public static function mulDiv(int $a, int $b, int $d): int
    {
        [$q, ] = self::divMod($a, $b, $d);

        return $q;
    }

    /**
     * round($a * $b / $d) with ties away from zero, exactly.
     *
     * HALF-UP, NOT BANKER'S ROUNDING, and that matches the legacy: MySQL
     * rounds `DECIMAL` half away from zero when it narrows a value, so this is
     * what the column itself would have done to the same number. Banker's
     * rounding would be defensible in isolation and wrong here — it would
     * disagree with the stored value by one unit on exact halves.
     *
     * @throws \ArithmeticError see {@see mulDiv()}
     */
    public static function mulDivRound(int $a, int $b, int $d): int
    {
        [$q, $r] = self::divMod($a, $b, $d);

        // 2 * $r >= $d, written so that the doubling cannot overflow: $r < $d
        // and $d is already bounded below PHP_INT_MAX / 3 by the guard.
        if ($r >= $d - $r) {
            if ($q === PHP_INT_MAX) {
                throw new \ArithmeticError('Rounding overflows the integer range.');
            }
            ++$q;
        }

        return $q;
    }

    /**
     * @return array{0: int, 1: int} quotient and remainder of $a * $b / $d
     *
     * @throws \ArithmeticError
     */
    private static function divMod(int $a, int $b, int $d): array
    {
        if ($d <= 0) {
            throw new \ArithmeticError('Division by a non-positive divisor.');
        }

        if ($a < 0 || $b < 0) {
            // Every caller in this module works with non-negative magnitudes;
            // a sign appears only in a subtraction, and is handled there. A
            // negative here means the caller lost track of one, which is worth
            // a failure rather than a silently floor-rounded result.
            throw new \ArithmeticError('Exact::mulDiv works on non-negative operands.');
        }

        // The halving loop below computes 2 * $r + $x with both below $d.
        if ($d > intdiv(PHP_INT_MAX, 3)) {
            throw new \ArithmeticError('Divisor too large for exact arithmetic.');
        }

        if ($a === 0 || $b === 0) {
            return [0, 0];
        }

        // Step 1: peel off the part of $a that divides $d evenly.
        //   $a * $b / $d  =  intdiv($a, $d) * $b  +  ($a % $d) * $b / $d
        // intdiv($a, $d) * $b is bounded by the final result, so it fits
        // whenever the answer does — but it has to be checked, because the
        // answer might not.
        $whole = intdiv($a, $d);
        $x     = $a % $d;

        $q = 0;
        if ($whole > 0) {
            if ($whole > intdiv(PHP_INT_MAX, $b)) {
                throw new \ArithmeticError('Result overflows the integer range.');
            }
            $q = $whole * $b;
        }

        if ($x === 0) {
            return [$q, 0];
        }

        // Step 2: the same peel on $b, so both operands of the loop are
        // strictly below $d.
        //   $x * $b / $d  =  $x * intdiv($b, $d)  +  $x * ($b % $d) / $d
        $bWhole = intdiv($b, $d);
        $y      = $b % $d;

        if ($bWhole > 0) {
            if ($x > intdiv(PHP_INT_MAX, $bWhole)) {
                throw new \ArithmeticError('Result overflows the integer range.');
            }
            $add = $x * $bWhole;
            if ($q > PHP_INT_MAX - $add) {
                throw new \ArithmeticError('Result overflows the integer range.');
            }
            $q += $add;
        }

        if ($y === 0) {
            return [$q, 0];
        }

        // Step 3: $x * $y / $d with 0 < $x, $y < $d. Double-and-add over the
        // bits of $y, carrying each overflow of $d into the quotient. Every
        // intermediate stays below 3 * $d, which the guard above bounds.
        $r   = 0;
        $acc = 0;

        for ($bit = self::highestBit($y); $bit >= 0; --$bit) {
            $r   *= 2;
            $acc *= 2;
            if ($r >= $d) {
                $r -= $d;
                ++$acc;
            }

            if (($y >> $bit) & 1) {
                $r += $x;
                if ($r >= $d) {
                    $r -= $d;
                    ++$acc;
                }
            }
        }

        if ($q > PHP_INT_MAX - $acc) {
            throw new \ArithmeticError('Result overflows the integer range.');
        }

        return [$q + $acc, $r];
    }

    /** Index of the most significant set bit of a positive integer. */
    private static function highestBit(int $n): int
    {
        $bit = 0;
        while (($n >> ($bit + 1)) !== 0) {
            ++$bit;
        }

        return $bit;
    }
}
