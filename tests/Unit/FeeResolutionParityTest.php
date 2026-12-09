<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\Domain\Calendar\Term;
use Plugins\SchoolFees\Domain\Fees\FeePrice;
use Plugins\SchoolFees\Domain\Fees\FeeResolver;
use Plugins\SchoolFees\Domain\Fees\FeeTable;
use Plugins\SchoolFees\Domain\ValueObjects\DailyRate;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;
use Plugins\SchoolFees\Tests\Support\LegacyFees;

/**
 * {@see FeeResolver} against the REAL `ohadaFrais()`, exhaustively.
 *
 * This is the one resolver replacing the legacy's two. The ledger's copy is
 * executable, so it is the oracle; the screen's copy is JavaScript and is
 * covered by {@see FeeResolutionTranscriptTest}, which claims much less.
 *
 * Every case below is built as BOTH a legacy `$frais` array and a
 * {@see FeeTable}, from one description, so the two cannot be given different
 * inputs by accident.
 */
final class FeeResolutionParityTest extends TestCase
{
    protected function setUp(): void
    {
        if (! LegacyFees::available()) {
            self::markTestSkipped('Elimu legacy tree absent — refusing to pass without the oracle.');
        }

        LegacyFees::load();

        $missing = LegacyFees::missingFunctions();
        if ($missing !== []) {
            self::fail('Legacy oracle is incomplete, missing: ' . implode(', ', $missing));
        }
    }

    /** The rate is irrelevant to these cases: every price is in USD. */
    private function rate(): DailyRate
    {
        return DailyRate::defaults('2026-11-08');
    }

    /**
     * One catalogue, in both shapes.
     *
     * @param array<string, array<string, string>>                 $type
     * @param array<string, array<string, array<int, string>>>     $trimestre
     * @param array<string, array<string, string>>                 $internat
     * @param array<string, array<string, string>>                 $individuel
     * @return array{0: array<string, mixed>, 1: FeeTable}
     */
    private function catalogue(
        array $type = [],
        array $trimestre = [],
        array $internat = [],
        array $individuel = [],
    ): array {
        $legacy = ['type' => [], 'trimestre' => [], 'internat' => [], 'individuel' => []];
        $table  = FeeTable::empty();

        foreach ($type as $class => $byType) {
            foreach ($byType as $label => $usd) {
                $legacy['type'][$class][$label] = (float) $usd;
                $table->withClassTypeFee($class, $label, FeePrice::dollarsOnly($usd));
            }
        }

        foreach ($trimestre as $class => $byType) {
            foreach ($byType as $label => $byTerm) {
                foreach ($byTerm as $number => $usd) {
                    $legacy['trimestre'][$class][$label][(int) $number] = (float) $usd;
                    $table->withTermFee($class, $label, Term::fromNumber((int) $number), Usd::of($usd));
                }
            }
        }

        foreach ($internat as $label => $byClass) {
            foreach ($byClass as $class => $usd) {
                $legacy['internat'][$label][$class] = (float) $usd;
                $table->withBoardingFee($label, $class, FeePrice::dollarsOnly($usd));
            }
        }

        foreach ($individuel as $studentId => $byType) {
            foreach ($byType as $label => $usd) {
                $legacy['individuel'][$studentId][$label] = (float) $usd;
                $table->withIndividualFee($studentId, $label, Usd::of($usd));
            }
        }

        return [$legacy, $table];
    }

    /**
     * Compare one lookup. Returns the pair so a caller can also assert a value.
     *
     * @param array<string, mixed> $legacy
     * @return array{0: float,1: string}
     */
    private function both(
        array $legacy,
        FeeTable $table,
        string $class,
        string $type,
        string $studentId = '',
        ?int $terme = null,
    ): array {
        $there = ohadaFrais($legacy, $class, $type, $studentId, $terme);
        $here  = (new FeeResolver($table, $this->rate()))->resolve(
            $class,
            $type,
            $studentId,
            $terme === null ? null : Term::fromNumber($terme),
        );

        self::assertSame(
            sprintf('%.8F', $there),
            $here->toDecimal(),
            sprintf(
                'ohadaFrais(class=%s, type=%s, student=%s, terme=%s) disagrees',
                $class,
                $type,
                $studentId === '' ? '-' : $studentId,
                $terme === null ? 'null' : (string) $terme,
            ),
        );

        return [$there, $here->toDecimal()];
    }

    #[Test]
    public function test_the_resolution_order_is_identical_over_every_combination(): void
    {
        // A catalogue exercising every rung at once, so each lookup has several
        // plausible answers and only the ORDER distinguishes them.
        [$legacy, $table] = $this->catalogue(
            type: [
                '6eme A'      => ['Minerval' => '50.00000000', 'Uniforme' => '20.00000000'],
                '__global__'  => ['Minerval' => '45.00000000', 'Transport' => '12.50000000'],
                '5eme B'      => ['Minerval' => '0.00000000'],   // zero: NOT configured
            ],
            trimestre: [
                '6eme A'     => ['Minerval' => [1 => '70.00000000', 2 => '55.00000000']],
                '__global__' => ['Minerval' => [3 => '60.00000000'],
                                 'Uniforme' => [1 => '0.00000000']], // zero STOPS the search
            ],
            internat: [
                'Internat'   => ['6eme A' => '100.00000000', '__global__' => '80.00000000'],
                'Demi-pension' => ['__global__' => '40.00000000'],
            ],
            individuel: [
                'STU-1' => ['Minerval' => '30.00000000'],
                'STU-2' => ['Minerval' => '0.00000000'],   // exemption
                'STU-3' => ['Internat' => '0.00000000'],   // exempt from boarding
            ],
        );

        $classes  = ['6eme A', '5eme B', '__global__', 'Classe inconnue', ''];
        $types    = ['Minerval', 'Uniforme', 'Transport', 'Internat', 'Demi-pension', 'Inexistant', ''];
        $students = ['', 'STU-1', 'STU-2', 'STU-3', 'STU-inconnu'];
        $termes   = [null, 1, 2, 3, 4];

        $compared = 0;
        foreach ($classes as $class) {
            foreach ($types as $type) {
                foreach ($students as $student) {
                    foreach ($termes as $terme) {
                        $this->both($legacy, $table, $class, $type, $student, $terme);
                        $compared++;
                    }
                }
            }
        }

        self::assertSame(5 * 7 * 5 * 5, $compared);
    }

    #[Test]
    public function test_zero_on_a_pupils_own_row_is_an_exemption_not_an_absent_price(): void
    {
        [$legacy, $table] = $this->catalogue(
            type: ['6eme A' => ['Minerval' => '50.00000000']],
            individuel: ['STU-2' => ['Minerval' => '0.00000000']],
        );

        // The pupil with a row pays nothing; the one without pays the class fee.
        [$there, $here] = $this->both($legacy, $table, '6eme A', 'Minerval', 'STU-2');
        self::assertSame(0.0, $there);
        self::assertSame('0.00000000', $here);

        [, $other] = $this->both($legacy, $table, '6eme A', 'Minerval', 'STU-9');
        self::assertSame('50.00000000', $other);
    }

    #[Test]
    public function test_a_negotiated_price_overrides_every_term_alike(): void
    {
        [$legacy, $table] = $this->catalogue(
            type: ['6eme A' => ['Minerval' => '50.00000000']],
            trimestre: ['6eme A' => ['Minerval' => [1 => '70.00000000', 2 => '55.00000000', 3 => '55.00000000']]],
            individuel: ['STU-1' => ['Minerval' => '30.00000000']],
        );

        foreach ([null, 1, 2, 3] as $terme) {
            [, $here] = $this->both($legacy, $table, '6eme A', 'Minerval', 'STU-1', $terme);
            self::assertSame('30.00000000', $here, "terme={$terme} should not change a negotiated price");
        }
    }

    #[Test]
    public function test_zero_at_the_class_level_falls_through_but_zero_for_a_term_does_not(): void
    {
        // The asymmetry both resolvers share: `isset` for terms, `> 0` for types.
        [$legacy, $table] = $this->catalogue(
            type: ['5eme B' => ['Minerval' => '0.00000000'], '__global__' => ['Minerval' => '45.00000000']],
            trimestre: ['5eme B' => ['Minerval' => [1 => '0.00000000']], '__global__' => ['Minerval' => [1 => '60.00000000']]],
        );

        // No term asked: the class's zero is "not configured" → global wins.
        [, $noTerm] = $this->both($legacy, $table, '5eme B', 'Minerval');
        self::assertSame('45.00000000', $noTerm);

        // Term 1 asked: the class's stored zero is a PRICE and stops the search.
        [, $term1] = $this->both($legacy, $table, '5eme B', 'Minerval', '', 1);
        self::assertSame('0.00000000', $term1);
    }

    #[Test]
    public function test_class_names_match_loosely_the_way_the_database_compares_them(): void
    {
        [$legacy, $table] = $this->catalogue(
            type: ['2ème année Électricité' => ['Minerval' => '42.00000000']],
        );

        // Both agree on the ASCII spelling of a precomposed stored name.
        $this->both($legacy, $table, '2eme annee Electricite', 'Minerval');
        $this->both($legacy, $table, '2ÈME ANNÉE ÉLECTRICITÉ', 'Minerval');
        $this->both($legacy, $table, '2ème  année   Électricité', 'Minerval');
        $this->both($legacy, $table, '  2ème année Électricité  ', 'Minerval');
    }

    #[Test]
    public function test_the_boarding_rung_takes_the_class_row_even_when_it_is_zero(): void
    {
        [$legacy, $table] = $this->catalogue(
            internat: ['Internat' => ['6eme A' => '0.00000000', '__global__' => '80.00000000']],
        );

        // `ohadaParClasse($bo, $classe) ?? ($bo['__global__'] ?? 0)` — the class
        // row EXISTS, so `??` does not reach the global; it is then 0, which
        // fails `> 0`, so the whole rung yields nothing.
        [, $here] = $this->both($legacy, $table, '6eme A', 'Internat');
        self::assertSame('0.00000000', $here);

        // A class with no row of its own does reach the global.
        [, $other] = $this->both($legacy, $table, '5eme B', 'Internat');
        self::assertSame('80.00000000', $other);
    }

    #[Test]
    public function test_an_unconfigured_fee_is_zero_in_both(): void
    {
        [$legacy, $table] = $this->catalogue(type: ['6eme A' => ['Minerval' => '50.00000000']]);

        [, $here] = $this->both($legacy, $table, '6eme A', 'Parascolaire');
        self::assertSame('0.00000000', $here);
    }

    #[Test]
    public function test_a_randomised_catalogue_agrees_on_every_lookup(): void
    {
        mt_srand(20261108);

        $classes = ['6eme A', '6eme B', '5eme A', '__global__', 'Terminale'];
        $types   = ['Minerval', 'Uniforme', 'Transport'];
        $pupils  = ['STU-1', 'STU-2', 'STU-3', 'STU-4'];

        $compared = 0;

        for ($round = 0; $round < 40; $round++) {
            $type = $trimestre = $internat = $individuel = [];

            foreach ($classes as $class) {
                foreach ($types as $label) {
                    if (mt_rand(0, 2) > 0) {
                        $type[$class][$label] = sprintf('%.8F', mt_rand(0, 9000) / 100);
                    }
                    if (mt_rand(0, 3) === 0) {
                        $trimestre[$class][$label][mt_rand(1, 3)] = sprintf('%.8F', mt_rand(0, 9000) / 100);
                    }
                }
            }

            foreach (['Internat', 'Demi-pension'] as $label) {
                foreach ([...$classes, '__global__'] as $class) {
                    if (mt_rand(0, 3) === 0) {
                        $internat[$label][$class] = sprintf('%.8F', mt_rand(0, 15000) / 100);
                    }
                }
            }

            foreach ($pupils as $pupil) {
                foreach ([...$types, 'Internat'] as $label) {
                    if (mt_rand(0, 4) === 0) {
                        $individuel[$pupil][$label] = sprintf('%.8F', mt_rand(0, 6000) / 100);
                    }
                }
            }

            [$legacy, $table] = $this->catalogue($type, $trimestre, $internat, $individuel);

            foreach ($classes as $class) {
                foreach ([...$types, 'Internat', 'Demi-pension'] as $label) {
                    foreach (['', ...$pupils] as $pupil) {
                        foreach ([null, 1, 2, 3] as $terme) {
                            $this->both($legacy, $table, $class, $label, $pupil, $terme);
                            $compared++;
                        }
                    }
                }
            }
        }

        self::assertSame(40 * 5 * 5 * 5 * 4, $compared);
    }
}
