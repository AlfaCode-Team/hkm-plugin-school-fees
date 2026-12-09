<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Support;

/**
 * Loads the REAL legacy fee code so this port can be diffed against it.
 *
 * NOT A TRANSCRIPT. Two files are required exactly as they ship:
 *
 *   `public/accounter/_ohada.php`     `ohadaFrais()`, `ohadaCleClasse()`,
 *                                     `ohadaParClasse()`, `ohadaTrimestres()`,
 *                                     `ohadaMoisFactures()`,
 *                                     `ohadaMoisTrimestriels()`,
 *                                     `ohadaMoisDuCycle()`,
 *                                     `ohadaOccurrencesCycle()`
 *   `public/accounter/_rates_lib.php` `tauxDefauts()`, `fraisTables()`
 *
 * Neither needs editing. Both begin with the same include guard —
 * `if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? ''))
 * { http_response_code(404); exit; }` — and under PHPUnit `SCRIPT_FILENAME` is
 * the phpunit binary, so the guard passes. `_ohada.php` pulls in
 * `api/_expense_lib.php`, whose guard passes for the same reason and which
 * defines functions without opening a database.
 *
 * So every assertion compares against the bytes that run in production. A
 * transcript would only prove the port agrees with my reading of the legacy,
 * which is the thing in question.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * WHAT CANNOT BE DIFFED, AND IS THEREFORE TESTED DIFFERENTLY.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * The resolver the ACCOUNTANT sees — `obtenirFraisClasse()` — is JAVASCRIPT,
 * in `accounter_dash.php`, inside a `<script>` block in a PHP template. There
 * is no Node on this machine and no JS engine in PHP, so it cannot be executed
 * as an oracle at all. That is not a gap this file can close, and pretending
 * otherwise would be the "type-checks clean" failure in another costume.
 *
 * So the two halves of the suite claim different things, and say which:
 *
 *   `*ParityTest`      executes `_ohada.php`/`_rates_lib.php` and asserts
 *                      equality. These prove agreement with the LEDGER.
 *   `*TranscriptTest`  asserts against tables of expected values read off the
 *                      JavaScript by hand, with the source line quoted beside
 *                      each case. These prove agreement with my READING of the
 *                      screen, and that is all they prove.
 *
 * Where the ledger and the screen disagree, the ledger is executable and the
 * screen is not — so the divergence is recorded from the side that can be run,
 * and `docs/PORT.md` names each one.
 *
 * WHY `available()` MATTERS: the Elimu tree is a sibling checkout, not a
 * dependency, so on a machine without it the differential tests must SKIP
 * rather than pass. A test that passes when its oracle is absent reports green
 * for a comparison that never happened.
 */
final class LegacyFees
{
    public const ROOT  = '/Users/user/Documents/HKMCODE/PROJECTS/ElimuSystem/public/accounter';
    public const OHADA = self::ROOT . '/_ohada.php';
    public const RATES = self::ROOT . '/_rates_lib.php';

    /** The JS resolver, quoted by the transcript tests. Never executed. */
    public const DASHBOARD = self::ROOT . '/accounter_dash.php';
    public const FOOTER    = self::ROOT . '/_footer.php';

    private static bool $loaded = false;

    private function __construct() {}

    public static function available(): bool
    {
        foreach ([self::OHADA, self::RATES] as $path) {
            if (! is_file($path) || ! is_readable($path)) {
                return false;
            }
        }

        return true;
    }

    /** @throws \RuntimeException when the tree is absent — check available() first */
    public static function load(): void
    {
        if (self::$loaded) {
            return;
        }

        if (! self::available()) {
            throw new \RuntimeException(
                'The Elimu legacy tree is not present under ' . self::ROOT
                . ' — differential tests must skip, never pass.',
            );
        }

        require_once self::OHADA;
        require_once self::RATES;

        self::$loaded = true;
    }

    /** The functions the differential tests call, so a missing one is loud. */
    public const REQUIRED_FUNCTIONS = [
        'ohadaFrais', 'ohadaCleClasse', 'ohadaParClasse', 'ohadaEstInternat',
        'ohadaTrimestres', 'ohadaMoisFactures', 'ohadaMoisTrimestriels',
        'ohadaOccurrencesCycle', 'ohadaMoisDuCycle',
        'tauxDefauts', 'fraisTables',
    ];

    /** @return list<string> the ones that did not turn up */
    public static function missingFunctions(): array
    {
        self::load();

        return array_values(array_filter(
            self::REQUIRED_FUNCTIONS,
            static fn (string $fn): bool => ! function_exists($fn),
        ));
    }

    /**
     * A line of the JS source, for a transcript test to quote.
     *
     * Reading the file rather than pasting the line into the test means a
     * transcript test FAILS when the legacy line it claims to transcribe is no
     * longer there — which is the only way a hand-read table can notice that
     * what it was read from has moved on.
     */
    public static function sourceContains(string $path, string $needle): bool
    {
        if (! is_file($path) || ! is_readable($path)) {
            return false;
        }

        return str_contains((string) file_get_contents($path), $needle);
    }
}
