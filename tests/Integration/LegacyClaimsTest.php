<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Integration;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\Tests\Support\LegacyTree;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * EVERY LEGACY CITATION IN THIS PLUGIN IS READ, AND ASSERTED, IN BOTH DIRECTIONS.
 *
 * 1. Each claim names a legacy file and a line range, and a fragment that must
 *    appear in that range. The fragment is checked against the source.
 * 2. Every `file.php:NN` or `file.php:NN-MM` in this plugin's code and docs must
 *    be a claim below, and every claim must be cited somewhere in the plugin.
 *
 * Where a citation's basename is shared by several legacy files, the claim names
 * the file it means by its path under `accounter/`, `stocks/` or the root.
 *
 * The legacy tree is not in this repository. Where it is not checked out, the
 * claims are NOT verified and the test skips with that reason.
 *
 * @covers \Plugins\SchoolFees\Tests\Support\LegacyTree
 */
final class LegacyClaimsTest extends TestCase
{
    /**
     * [ citation as basename:range, path under public/, first line, last line, fragments ]
     *
     * @var list<array{0:string,1:string,2:int,3:int,4:list<string>}>
     */
    private const CLAIMS = [
        ['_bootstrap.php:146', 'accounter/_bootstrap.php', 146, 146, ['$SCHOOL_YEAR_MONTHS = [8, 9, 10, 11, 0, 1, 2, 3, 4, 5];']],
        ['_bootstrap.php:150', 'accounter/_bootstrap.php', 150, 150, ['Add is_individual column to payment_types']],
        ['_bootstrap.php:158', 'accounter/_bootstrap.php', 158, 158, ['Widen the enum for schools']],
        ['_bootstrap.php:183', 'accounter/_bootstrap.php', 183, 183, ['CREATE TABLE IF NOT EXISTS `class_term_fees`']],
        ['_bootstrap.php:210', 'accounter/_bootstrap.php', 210, 210, ['$ckPM=']],
        ['_bootstrap.php:211', 'accounter/_bootstrap.php', 211, 211, ['$ckPR=']],
        ['_bootstrap.php:215', 'accounter/_bootstrap.php', 215, 215, ['CREATE TABLE IF NOT EXISTS `school_currency`']],
        ['_bootstrap.php:233', 'accounter/_bootstrap.php', 233, 233, ['$ckRB=']],
        ['_bootstrap.php:237', 'accounter/_bootstrap.php', 237, 237, ['$ckPS=']],
        ['_bootstrap.php:244', 'accounter/_bootstrap.php', 244, 244, ['CREATE TABLE IF NOT EXISTS `class_type_fees`']],
        ['_bootstrap.php:247', 'accounter/_bootstrap.php', 247, 247, ['canonical unit for all payment math']],
        ['_bootstrap.php:259', 'accounter/_bootstrap.php', 259, 259, ['class_fees.fee_usd was DECIMAL(10,2)']],
        ['_bootstrap.php:281', 'accounter/_bootstrap.php', 281, 281, ['CREATE TABLE IF NOT EXISTS `payment_groups`']],
        ['_bootstrap.php:316', 'accounter/_bootstrap.php', 316, 316, ['ALTER TABLE `payments`']],
        ['_bootstrap.php:481', 'accounter/_bootstrap.php', 481, 481, ['CREATE TABLE IF NOT EXISTS `internat_fees`']],
        ['_bootstrap.php:481-486', 'accounter/_bootstrap.php', 481, 486, ['CREATE TABLE IF NOT EXISTS `internat_fees`', 'ALTER TABLE `internat_fees` ADD COLUMN `label`']],
        ['_bootstrap.php:492', 'accounter/_bootstrap.php', 492, 492, ['CREATE TABLE IF NOT EXISTS `individual_fees`']],
        ['_ohada.php:343', 'accounter/_ohada.php', 343, 343, ['function ohadaFrais(array $frais']],
        ['_ohada.php:442', 'accounter/_ohada.php', 442, 442, ['return [8, 9, 10, 11, 0, 1, 2, 3, 4, 5];']],
        ['_rates_lib.php:66', 'accounter/_rates_lib.php', 66, 66, ['CREATE TABLE IF NOT EXISTS `exchange_rates_daily`']],
        ['accounter_dash.php:29', 'accounter/accounter_dash.php', 29, 29, ['WHERE school_id=:sid AND (status IS NULL']],
        ['accounter_dash.php:1045', 'accounter/accounter_dash.php', 1045, 1045, ['function obtenirFraisClasse(']],
        ['admin_AutoArchive.php:159', 'admin_AutoArchive.php', 159, 159, ['ALTER TABLE `payments` ADD COLUMN `status`']],
        ['admin_MainArchive.php:62', 'admin_MainArchive.php', 62, 62, ['ALTER TABLE `payments` ADD COLUMN `status`']],
        ['_expense_lib.php:124', 'accounter/api/_expense_lib.php', 124, 124, ['SUM(CAST(payment AS DECIMAL(18,4)))']],
        ['saveClassFee.php:312', 'accounter/api/saveClassFee.php', 312, 312, ['INSERT INTO class_fees (school_id, class_level, fee_usd)']],
        ['save_school_currency.php:5', 'accounter/api/save_school_currency.php', 5, 5, ["require __DIR__ . '/_auth_guard.php'"]],
        ['save_school_currency.php:21', 'accounter/api/save_school_currency.php', 21, 21, ["'currency'=>\$row ? \$row['currency'] : 'USD'"]],
        ['save_school_currency.php:28', 'accounter/api/save_school_currency.php', 28, 28, ['INSERT INTO school_currency (school_id, currency)']],
        ['_footer.php:59', 'stocks/_footer.php', 59, 59, ['write school_currency']],
    ];

    protected function setUp(): void
    {
        if (!LegacyTree::available()) {
            $this->markTestSkipped(
                'The legacy tree is not checked out at ' . LegacyTree::ROOT
                . ': the legacy claims are NOT verified on this machine.',
            );
        }
    }

    public function test_every_claimed_fragment_is_on_the_line_it_names(): void
    {
        foreach (self::CLAIMS as [$token, $path, $first, $last, $fragments]) {
            $lines = LegacyTree::lines($path);

            $this->assertGreaterThanOrEqual(1, $first, $token);
            $this->assertLessThanOrEqual(count($lines), $last, "{$token}: beyond the end of {$path}");

            $window = implode("\n", array_slice($lines, $first - 1, $last - $first + 1));

            foreach ($fragments as $fragment) {
                $this->assertStringContainsString(
                    $fragment,
                    $window,
                    "{$token}: « {$fragment} » is not in {$path} lines {$first}-{$last}",
                );
            }
        }
    }

    public function test_every_citation_in_this_plugin_is_a_claim_and_every_claim_is_cited(): void
    {
        $cited   = $this->citationsInThisPlugin();
        $claimed = array_map(static fn (array $c): string => $c[0], self::CLAIMS);

        $this->assertSame(
            [],
            array_values(array_diff($cited, $claimed)),
            'cited in code or docs but never asserted: add a CLAIMS entry that reads the line',
        );
        $this->assertSame(
            [],
            array_values(array_diff($claimed, $cited)),
            'asserted but cited nowhere in this plugin: cite it, or delete the claim',
        );
    }

    /** @return list<string> distinct basename:range tokens found in code and docs */
    private function citationsInThisPlugin(): array
    {
        $root  = dirname(__DIR__, 2);
        $found = [];

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            $path = $file->getPathname();

            if (!preg_match('/\.(php|md)$/', $path)) {
                continue;
            }
            if (str_contains($path, '/vendor/') || str_contains($path, '/storage/')) {
                continue;
            }
            // This file names every claim as data; scanning it would only count the list.
            if (str_ends_with($path, '/LegacyClaimsTest.php')) {
                continue;
            }

            preg_match_all(
                '/([A-Za-z0-9_.\-]+\.php):(\d+(?:-\d+)?)/',
                (string) file_get_contents($path),
                $m,
                PREG_SET_ORDER,
            );

            foreach ($m as $hit) {
                $found[$hit[1] . ':' . $hit[2]] = true;
            }
        }

        $keys = array_keys($found);
        sort($keys);

        return $keys;
    }
}
