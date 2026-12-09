<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\Domain\Calendar\SchoolCalendar;
use Plugins\SchoolFees\Domain\Calendar\Term;
use Plugins\SchoolFees\Domain\Fees\BillingCycle;
use Plugins\SchoolFees\Domain\Fees\FeePrice;
use Plugins\SchoolFees\Domain\Fees\FeeResolver;
use Plugins\SchoolFees\Domain\Fees\FeeTable;
use Plugins\SchoolFees\Domain\ValueObjects\Currency;
use Plugins\SchoolFees\Domain\ValueObjects\DailyRate;
use Plugins\SchoolFees\Domain\ValueObjects\ExchangeRate;
use Plugins\SchoolFees\Domain\ValueObjects\Money;
use Plugins\SchoolFees\Domain\ValueObjects\Provenance;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;
use Plugins\SchoolFees\Tests\Support\LegacyFees;

/**
 * ══════════════════════════════════════════════════════════════════════════
 *  THE JAVASCRIPT HALF — AND THIS TEST CLAIMS MUCH LESS THAN THE PARITY ONES.
 * ══════════════════════════════════════════════════════════════════════════
 *
 * The resolver the ACCOUNTANT sees — `obtenirFraisClasse()` — is JavaScript,
 * inside a `<script>` block in `accounter_dash.php`. There is no Node on this
 * machine and no JS engine in PHP, so it CANNOT BE EXECUTED as an oracle.
 *
 * {@see FeeResolutionParityTest} runs the real `ohadaFrais()` and asserts
 * equality: it proves agreement with the LEDGER. This file asserts against
 * values read off the JavaScript BY HAND. It proves agreement with my reading
 * of the screen, and that is all it proves — saying otherwise would be the
 * "type-checks clean" claim in another costume.
 *
 * What it does do, which a pasted table would not: every case quotes the source
 * line it was read from, through {@see LegacyFees::sourceContains()}, so if the
 * legacy line moves or changes the test FAILS rather than continuing to assert
 * something about code that no longer exists.
 */
final class FeeResolutionTranscriptTest extends TestCase
{
    protected function setUp(): void
    {
        if (! LegacyFees::available()) {
            self::markTestSkipped('Elimu legacy tree absent — refusing to pass without the source.');
        }
    }

    private function rate(string $cdf = '2800.0000'): DailyRate
    {
        return DailyRate::of(
            '2026-11-08',
            ExchangeRate::of($cdf, Currency::CDF),
            ExchangeRate::of('3700.0000', Currency::UGX),
            Provenance::Set,
            'saisi',
        );
    }

    #[Test]
    public function test_the_native_amount_wins_over_the_usd_mirror_and_the_class_wins_over_the_global(): void
    {
        // The loop body, read from accounter_dash.php:
        //
        //     for (const key of [cl, '__global__']) {
        //       const usd = fraisEnUsd(fraisPourClasse(classTypeFeesNative, key)?.[type]);
        //       if (usd > 0) return usd;
        //       const parType = fraisPourClasse(classTypeFees, key);
        //       if (parType && parType[type] > 0) return parType[type];
        //     }
        self::assertTrue(
            LegacyFees::sourceContains(
                LegacyFees::DASHBOARD,
                "const usd = fraisEnUsd(fraisPourClasse(classTypeFeesNative, key)?.[type]);",
            ),
            'obtenirFraisClasse() no longer reads the native map first.',
        );

        $rate = $this->rate();

        // A class row with BOTH: the native amount decides. 40 000 CDF at
        // 2 800 = 14.28571429 USD, not the stale 12.00 mirror.
        $table = FeeTable::empty()->withClassTypeFee(
            '6eme A',
            'Minerval',
            FeePrice::fromRow('40000.0000', 'CDF', '12.00000000'),
        );

        self::assertSame(
            '14.28571429',
            (new FeeResolver($table, $rate))->resolve('6eme A', 'Minerval')->toDecimal(),
        );

        // THE SURPRISING PART, reproduced: a `__global__` row with a live
        // native amount LOSES to a class row carrying only a stale mirror,
        // because the loop is over the KEY and tries both maps per key.
        $table = FeeTable::empty()
            ->withClassTypeFee('6eme A', 'Minerval', FeePrice::dollarsOnly('12.00000000'))
            ->withClassTypeFee('__global__', 'Minerval', FeePrice::fromRow('40000.0000', 'CDF', '0.00000000'));

        self::assertSame(
            '12.00000000',
            (new FeeResolver($table, $rate))->resolve('6eme A', 'Minerval')->toDecimal(),
            'the class row wins even when it is only a stale mirror',
        );
    }

    #[Test]
    public function test_a_franc_price_follows_the_rate_which_is_where_the_screen_and_the_ledger_part(): void
    {
        // `fraisEnUsd()`, read from accounter_dash.php:
        //
        //     const r = (cur === 'CDF') ? rates.CDF : (cur === 'UGX') ? rates.UGX : 1;
        //     return (r > 0) ? amt / r : amt;
        self::assertTrue(
            LegacyFees::sourceContains(LegacyFees::DASHBOARD, 'return (r > 0) ? amt / r : amt;'),
            'fraisEnUsd() no longer divides by the current rate.',
        );

        $table = FeeTable::empty()->withClassTypeFee(
            '6eme A',
            'Minerval',
            // The mirror was written when the rate was 2 800.
            FeePrice::fromRow('40000.0000', 'CDF', '14.28571429'),
        );

        // At 2 800 the two agree.
        self::assertSame(
            '14.28571429',
            (new FeeResolver($table, $this->rate('2800.0000')))->resolve('6eme A', 'Minerval')->toDecimal(),
        );

        // At 3 100 the SCREEN says 12.90322581 and the LEDGER — which reads
        // only `fee_usd` — still says 14.28571429, until somebody opens the
        // till and `fraisResynchroniser()` rewrites the mirror.
        self::assertSame(
            '12.90322581',
            (new FeeResolver($table, $this->rate('3100.0000')))->resolve('6eme A', 'Minerval')->toDecimal(),
        );

        // The ledger's reading, measured against the real function: it SELECTs
        // only fee_usd, so it cannot see the native amount at all.
        LegacyFees::load();
        self::assertSame(
            14.28571429,
            ohadaFrais(['type' => ['6eme A' => ['Minerval' => 14.28571429]]], '6eme A', 'Minerval'),
        );
        self::assertFalse(
            LegacyFees::sourceContains(LegacyFees::OHADA, 'fee_amount'),
            'ohadaChargerFrais() now selects the native amount; this divergence is closed.',
        );

        // This port takes the native amount as authoritative, so there is ONE
        // answer and it is the screen's — a price is a decision, and a school
        // that set boarding at 40 000 CDF did not agree to a drifting figure.
    }

    #[Test]
    public function test_a_boarding_fees_periodicity_is_invisible_to_cycleFrais(): void
    {
        // `cycleFrais()`, read from _footer.php:
        //
        //     const c = PAYMENT_CYCLES[type];
        //     return (c === 'unique' || c === 'trimestriel') ? c : 'mensuel';
        self::assertTrue(
            LegacyFees::sourceContains(
                LegacyFees::FOOTER,
                "return (c === 'unique' || c === 'trimestriel') ? c : 'mensuel';",
            ),
            'cycleFrais() no longer defaults to mensuel.',
        );

        // PAYMENT_CYCLES is built from `payment_types`, and boarding labels are
        // deliberately NOT in payment_types — _bootstrap.php says so: "ils ne
        // figurent pas dans payment_types, d'où PAYMENT_CYCLES est construit".
        // So `cycleFrais('Internat')` is 'mensuel' whatever
        // internat_fees.billing_cycle holds, and a school that sets boarding to
        // 'unique' is billed for it ten times.
        self::assertSame(BillingCycle::Monthly, BillingCycle::stored(null));

        // Here the boarding table's own column is read, and it WINS over
        // payment_types for a boarding label.
        $table = FeeTable::empty()
            ->withCycle('Internat', BillingCycle::Monthly)             // as if it were there
            ->withBoardingFee('Internat', '__global__', FeePrice::dollarsOnly('80.00000000'))
            ->withBoardingCycle('Internat', BillingCycle::Once);

        self::assertSame(BillingCycle::Once, $table->cycleOf('Internat'));
        self::assertTrue($table->isBoardingLabel('Internat'));

        // The cost of the difference, on the standard ten-month calendar.
        $calendar = SchoolCalendar::standard();
        $resolver = new FeeResolver($table, $this->rate());

        self::assertSame(
            '80.00000000',
            $resolver->totalFor('6eme A', 'Internat', $calendar->months, $calendar)->toDecimal(),
            'once a year',
        );
        self::assertSame(
            10,
            BillingCycle::Monthly->occurrencesIn($calendar->months, $calendar),
            'the legacy would bill it ten times',
        );
    }

    #[Test]
    public function test_a_termly_fee_with_per_term_prices_is_summed_not_multiplied(): void
    {
        // `occurrencesFrais()` returns a COUNT and every caller multiplies by
        // one price. Read from _footer.php:
        //
        //     const vus = new Set(liste.map(trimestreDuMois).filter(i => i >= 0));
        //     return vus.size || 1;
        self::assertTrue(
            LegacyFees::sourceContains(LegacyFees::FOOTER, 'return vus.size || 1;'),
            'occurrencesFrais() no longer returns a term count.',
        );

        $calendar = SchoolCalendar::standard();

        // A school charging 70 / 55 / 55 — the four-month term costs more.
        $table = FeeTable::empty()
            ->withCycle('Minerval', BillingCycle::Termly)
            ->withClassTypeFee('6eme A', 'Minerval', FeePrice::dollarsOnly('55.00000000'))
            ->withTermFee('6eme A', 'Minerval', Term::fromNumber(1), Usd::of('70.00000000'))
            ->withTermFee('6eme A', 'Minerval', Term::fromNumber(2), Usd::of('55.00000000'))
            ->withTermFee('6eme A', 'Minerval', Term::fromNumber(3), Usd::of('55.00000000'));

        $resolver = new FeeResolver($table, $this->rate());

        // The whole year: 70 + 55 + 55 = 180.
        self::assertSame(
            '180.00000000',
            $resolver->totalFor('6eme A', 'Minerval', $calendar->months, $calendar)->toDecimal(),
        );

        // The legacy's shape — count × one price — gives 3 × whichever price
        // the lookup returned. Reproduced for contrast:
        $count    = BillingCycle::Termly->occurrencesIn($calendar->months, $calendar);
        $onePrice = $resolver->resolve('6eme A', 'Minerval', '', Term::fromNumber(1));
        self::assertSame(3, $count);
        self::assertSame('70.00000000', $onePrice->toDecimal());
        self::assertSame(
            '210.00000000',
            $onePrice->plus($onePrice)->plus($onePrice)->toDecimal(),
            'three times the FIRST term is 30 dollars too much',
        );

        // And a single term is its own price, not a third of the year.
        self::assertSame(
            '70.00000000',
            $resolver->totalFor('6eme A', 'Minerval', [8, 9, 10, 11], $calendar)->toDecimal(),
        );
        self::assertSame(
            '55.00000000',
            $resolver->totalFor('6eme A', 'Minerval', [0, 1, 2], $calendar)->toDecimal(),
        );
    }

    #[Test]
    public function test_a_one_off_fee_is_charged_once_however_many_months_are_ticked(): void
    {
        // `occurrencesFrais()`: `if (cycle === 'unique') return 1;`
        self::assertTrue(
            LegacyFees::sourceContains(LegacyFees::FOOTER, "if (cycle === 'unique') return 1;"),
            'occurrencesFrais() no longer short-circuits a one-off.',
        );

        $calendar = SchoolCalendar::standard();
        $table    = FeeTable::empty()
            ->withCycle('Uniforme', BillingCycle::Once)
            ->withClassTypeFee('6eme A', 'Uniforme', FeePrice::dollarsOnly('20.00000000'));

        $resolver = new FeeResolver($table, $this->rate());

        foreach ([[8], [8, 9], $calendar->months, []] as $months) {
            self::assertSame(
                '20.00000000',
                $resolver->totalFor('6eme A', 'Uniforme', $months, $calendar)->toDecimal(),
                'a uniform is a uniform',
            );
        }

        // The defect the legacy's comment remembers: "the same class of error
        // that made a $20 uniforme read as $200". Ten months of a one-off:
        self::assertSame(
            10,
            BillingCycle::Monthly->occurrencesIn($calendar->months, $calendar),
            'which, mislabelled as mensuel, is exactly $200',
        );
    }

    #[Test]
    public function test_the_native_price_round_trips_through_the_rate(): void
    {
        // The arithmetic the screen does, in exact integers. 40 000 CDF at
        // 2 800 should come back as 40 000 CDF, which is what makes
        // "a price is a decision" true rather than aspirational.
        $rate   = ExchangeRate::of('2800.0000', Currency::CDF);
        $native = Money::of('40000.0000', Currency::CDF);

        $usd = $rate->toUsd($native);
        self::assertSame('14.28571429', $usd->toDecimal());

        $back = $rate->fromUsd($usd);
        self::assertSame('40000.0000', $back->toDecimal());
        self::assertSame(Currency::CDF, $back->currency);

        // And over a spread of amounts and rates, the round trip never loses
        // more than the last place of the native scale.
        mt_srand(20261108);
        $worst = 0;

        for ($i = 0; $i < 2_000; $i++) {
            $amount = sprintf('%d.%04d', mt_rand(1, 500_000), mt_rand(0, 9_999));
            $r      = sprintf('%d.%04d', mt_rand(500, 5_000), mt_rand(0, 9_999));

            $money = Money::of($amount, Currency::CDF);
            $rate  = ExchangeRate::of($r, Currency::CDF);
            $round = $rate->fromUsd($rate->toUsd($money));

            $drift = abs($round->units - $money->units);
            $worst = max($worst, $drift);
        }

        self::assertLessThanOrEqual(
            1,
            $worst,
            'a native price must survive the trip through dollars to within one ten-thousandth',
        );
    }
}
