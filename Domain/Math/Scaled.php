<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Math;

/**
 * Decimal strings in, integer units out — and back.
 *
 * The seam between a `DECIMAL(p,s)` column and the integer this module does
 * arithmetic on. Shared by {@see \Plugins\SchoolFees\Domain\ValueObjects\Money}
 * (scale 4) and {@see \Plugins\SchoolFees\Domain\ValueObjects\Usd}
 * (scale 8) so the two cannot drift in how they read a number.
 *
 * MONEY CROSSES EVERY BOUNDARY AS A DECIMAL STRING. Not a float: `0.1 + 0.2`
 * is not `0.3`, and a float that has been through JSON has already lost
 * whatever the seventeenth digit was. The legacy cast every amount with
 * `(float)` on the way in and relied on MySQL to round it on the way out,
 * which is why its own comparisons all needed epsilons — `$amountUsd >
 * $plafond + 0.005` in saveExpense.php, `$paidUsd + 0.01 >= $owedUsd` in
 * exp_refresh_return_status(). Exact integers need none, and this module has
 * none.
 */
final class Scaled
{
    private function __construct() {}

    /**
     * Parse a decimal string into integer units at $scale.
     *
     * MORE DECIMAL PLACES THAN THE COLUMN HOLDS IS REFUSED, not rounded. The
     * legacy would have let MySQL quietly round `10.00005` CDF to `10.0001`
     * and reported success; the operator would then see a figure they did not
     * type and have no way to tell where it came from. Refusing names the
     * limit instead. Rounding IS correct for a COMPUTED value — a currency
     * conversion lands on a non-terminating decimal and has to be rounded
     * somewhere — but that path goes through {@see Exact::mulDivRound()}, not
     * through here.
     *
     * @throws \InvalidArgumentException when the text is not a plain decimal,
     *                                   carries too many places, or overflows.
     */
    public static function parse(string $raw, int $scale, string $what = 'Le montant'): int
    {
        $text = trim($raw);

        if ($text === '') {
            throw new \InvalidArgumentException("{$what} est requis.");
        }

        // Deliberately narrow: an optional sign, digits, and at most one
        // point. No thousands separators, no comma decimal, no exponent. A
        // French operator types "1 234,56" into a form, and the place to
        // translate that into "1234.56" is the form — not here, where the same
        // string also arrives from the database and from another service.
        if (preg_match('/^([+-]?)(\d+)(?:\.(\d*))?$/', $text, $m) !== 1) {
            throw new \InvalidArgumentException(
                "{$what} doit être un nombre décimal, par exemple 1250.00.",
            );
        }

        $negative = $m[1] === '-';
        $whole    = $m[2];
        $frac     = $m[3] ?? '';

        if (strlen($frac) > $scale) {
            // rtrim only the zeros about to be discarded: "1.50" at scale 1 is
            // exact, "1.55" is not.
            $frac = rtrim($frac, '0');
            if (strlen($frac) > $scale) {
                throw new \InvalidArgumentException(
                    "{$what} ne peut pas avoir plus de {$scale} décimales.",
                );
            }
        }

        $digits = ltrim($whole . str_pad($frac, $scale, '0'), '0');

        if ($digits === '') {
            return 0;
        }

        if (self::exceedsIntMax($digits)) {
            throw new \InvalidArgumentException("{$what} est trop élevé.");
        }

        $units = (int) $digits;

        return $negative ? -$units : $units;
    }

    /**
     * Render integer units as the decimal string the column stores.
     *
     * Always exactly $scale places, because that is what the column holds and
     * a value that round-trips through the database has to compare equal to
     * itself. Zero at scale 4 is '0.0000', not '0'.
     */
    public static function format(int $units, int $scale): string
    {
        $sign = $units < 0 ? '-' : '';
        // Magnitude as text: intdiv on PHP_INT_MIN overflows and abs() on it
        // returns a float. No amount reaches it, but the safe form costs
        // nothing.
        $magnitude = $units < 0 ? substr((string) $units, 1) : (string) $units;

        if ($scale === 0) {
            return $sign . $magnitude;
        }

        $magnitude = str_pad($magnitude, $scale + 1, '0', STR_PAD_LEFT);

        return $sign . substr($magnitude, 0, -$scale) . '.' . substr($magnitude, -$scale);
    }

    /**
     * Render for a person to read: thousands separated, two decimal places.
     *
     * Used only in refusal messages, which quote figures back at an operator
     * who has to act on them. number_format() would take a float, so the
     * grouping is done on the digit string.
     */
    public static function human(int $units, int $scale): string
    {
        $exact = self::format($units, $scale);
        $sign  = str_starts_with($exact, '-') ? '-' : '';
        $exact = ltrim($exact, '-');

        [$whole, $frac] = $scale === 0 ? [$exact, ''] : explode('.', $exact, 2);

        $shown = str_pad(substr($frac, 0, 2), 2, '0');

        // A NON-ZERO AMOUNT IS NEVER SHOWN AS ZERO. Two places is right for
        // reading a figure, and wrong when the figure is smaller than that:
        // "Reste à payer : 0.00 USD" while refusing a payment of 0.0002 tells
        // the parent the fees are settled and then will not let them settle
        // them. It matters more here than anywhere: a single franc at a
        // plausible rate is $0.00035714, so a school taking cash in francs
        // produces sub-cent balances routinely. Below two places, every place
        // is shown.
        if ($units !== 0 && ltrim($whole, '0') === '' && ltrim($shown, '0') === '') {
            $shown = rtrim($frac, '0');
        }

        return $sign . self::group($whole) . '.' . $shown;
    }

    /**
     * Group a non-negative digit string in threes. Done on the digits because
     * number_format() takes a float, which is the thing this file avoids.
     */
    private static function group(string $digits): string
    {
        $out = '';
        $len = strlen($digits);

        for ($i = 0; $i < $len; $i++) {
            if ($i > 0 && ($len - $i) % 3 === 0) {
                $out .= ' ';
            }
            $out .= $digits[$i];
        }

        return $out;
    }

    /**
     * Is this digit string greater than PHP_INT_MAX? Compared as TEXT, because
     * casting it in order to compare it is exactly what is being guarded
     * against — (int) on an overlarge numeric string saturates silently.
     */
    private static function exceedsIntMax(string $digits): bool
    {
        $max = (string) PHP_INT_MAX;

        if (strlen($digits) !== strlen($max)) {
            return strlen($digits) > strlen($max);
        }

        return strcmp($digits, $max) > 0;
    }
}
