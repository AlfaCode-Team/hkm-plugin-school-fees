<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\Domain\Calendar\SchoolCalendar;
use Plugins\SchoolFees\Domain\Calendar\Term;
use Plugins\SchoolFees\Domain\Fees\BillingCycle;
use Plugins\SchoolFees\Tests\Support\LegacyFees;

/**
 * {@see SchoolCalendar} against the REAL `_ohada.php` calendar functions.
 *
 * The term split decides what a per-term fee costs, so a one-month drift here
 * moves a whole term's revenue between two accounting periods.
 */
final class CalendarParityTest extends TestCase
{
    protected function setUp(): void
    {
        if (! LegacyFees::available()) {
            self::markTestSkipped('Elimu legacy tree absent — refusing to pass without the oracle.');
        }

        LegacyFees::load();
    }

    #[Test]
    public function test_the_billed_months_are_the_same_list_in_the_same_order(): void
    {
        self::assertSame(
            ohadaMoisFactures(),
            SchoolCalendar::standard()->months,
            'September → June, in order. Sorting it would move the long term to January.',
        );

        // And the OTHER legacy declaration of the same list agrees. Two
        // sources, so a test that read only one would not notice a drift.
        self::assertTrue(
            LegacyFees::sourceContains(
                LegacyFees::ROOT . '/_bootstrap.php',
                '$SCHOOL_YEAR_MONTHS = [8, 9, 10, 11, 0, 1, 2, 3, 4, 5];',
            ),
            '_bootstrap.php no longer declares the calendar this port was built against.',
        );
    }

    #[Test]
    public function test_the_term_split_is_identical_for_every_calendar_length(): void
    {
        $compared = 0;

        // Every length from 1 to 12, walking the school year from September so
        // the months are plausible rather than 0..n. Twelve is the ceiling: a
        // thirteenth month would duplicate one, SchoolCalendar::of() drops
        // duplicates, and the two sides would then be compared on lists of
        // different lengths.
        $ring = [];
        for ($i = 0; $i < 12; $i++) {
            $ring[] = (8 + $i) % 12;
        }

        for ($n = 1; $n <= 12; $n++) {
            $months = array_slice($ring, 0, $n);

            $here  = SchoolCalendar::of($months)->terms();
            $there = ohadaTrimestres($months);

            self::assertSame($there, $here, 'calendar length ' . count($months));
            $compared++;
        }

        self::assertSame(12, $compared);
    }

    #[Test]
    public function test_the_standard_year_splits_four_three_three(): void
    {
        self::assertSame(
            [[8, 9, 10, 11], [0, 1, 2], [3, 4, 5]],
            SchoolCalendar::standard()->terms(),
        );
        self::assertSame([[8, 9, 10, 11], [0, 1, 2], [3, 4, 5]], ohadaTrimestres());
    }

    #[Test]
    public function test_an_eleven_month_year_puts_the_whole_remainder_on_the_first_term(): void
    {
        // 5/3/3, NOT 4/4/3 — the answer a reader "balancing the buckets" would
        // produce, and the one school.curriculum produces for teaching phases.
        $eleven = [8, 9, 10, 11, 0, 1, 2, 3, 4, 5, 6];

        self::assertSame(
            [[8, 9, 10, 11, 0], [1, 2, 3], [4, 5, 6]],
            SchoolCalendar::of($eleven)->terms(),
        );
        self::assertSame(ohadaTrimestres($eleven), SchoolCalendar::of($eleven)->terms());
    }

    #[Test]
    public function test_an_empty_calendar_cannot_be_ASKED_about_in_the_legacy_and_the_guard_for_it_is_dead_code(): void
    {
        // MEASURED, and not what the source reads like.
        //
        // `ohadaTrimestres()` opens with what looks like a careful guard:
        //
        //     $cal = $calendrier ?: ohadaMoisFactures();
        //     $n   = count($cal);
        //     if ($n === 0) return [];
        //
        // but `?:` tests FALSINESS, and an empty array is falsy — so passing
        // `[]` substitutes the standard September-to-June calendar and `$n` is
        // 10. The `$n === 0` branch is UNREACHABLE: there is no argument for
        // which it fires.
        self::assertSame(ohadaTrimestres(), ohadaTrimestres([]));
        self::assertSame([[8, 9, 10, 11], [0, 1, 2], [3, 4, 5]], ohadaTrimestres([]));

        // The browser does the same thing, by a different route — an explicit
        // `.length` test with the calendar hard-coded as the fallback:
        self::assertTrue(
            LegacyFees::sourceContains(
                LegacyFees::FOOTER,
                '? SCHOOL_YEAR_MONTHS : [8, 9, 10, 11, 0, 1, 2, 3, 4, 5]',
            ),
            '_footer.php no longer falls back to the hard-coded calendar.',
        );

        // So a school that has configured NO billed months is billed on
        // September-to-June anyway, on both sides, silently. This port returns
        // no terms instead: a school that bills no months has no terms, and
        // billing it on a calendar nobody chose is the more expensive answer.
        self::assertSame([], SchoolCalendar::of([])->terms());
        self::assertSame(0, SchoolCalendar::of([])->termCount());
        self::assertNull(SchoolCalendar::of([])->termOf(8));
    }

    #[Test]
    public function test_the_month_a_per_term_fee_posts_on_is_the_terms_first(): void
    {
        $calendar = SchoolCalendar::standard();

        $here = [];
        foreach ($calendar->terms() as $rank => $_) {
            $here[] = $calendar->billingMonthOf(Term::fromRank($rank));
        }

        self::assertSame(ohadaMoisTrimestriels(), $here);
        self::assertSame([8, 0, 3], $here);
    }

    #[Test]
    public function test_the_months_a_cycle_bills_match_the_legacy(): void
    {
        $calendar = SchoolCalendar::standard();

        // 'unique' → the calendar's FIRST month, which is September.
        self::assertSame([8], ohadaMoisDuCycle('unique'));
        self::assertSame(8, $calendar->months[0]);

        self::assertSame([8, 0, 3], ohadaMoisDuCycle('trimestriel'));
        self::assertSame($calendar->months, ohadaMoisDuCycle('mensuel'));

        // An unknown cycle bills monthly, in both. The legacy's reason is
        // right: "a bad value never silently divides a school's revenue."
        self::assertSame($calendar->months, ohadaMoisDuCycle('hebdomadaire'));
        self::assertSame(BillingCycle::Monthly, BillingCycle::stored('hebdomadaire'));
    }

    #[Test]
    public function test_the_legacy_counts_occurrences_per_YEAR_while_this_port_counts_them_per_PAYMENT(): void
    {
        // A MEASURED DIVERGENCE IN THE QUESTION, not in the answer.
        //
        // `ohadaOccurrencesCycle()` answers "how many times a year is a fee of
        // this periodicity charged?" — a property of the calendar alone:
        self::assertSame(3,  ohadaOccurrencesCycle('trimestriel'));
        self::assertSame(1,  ohadaOccurrencesCycle('unique'));
        self::assertSame(10, ohadaOccurrencesCycle('mensuel'));

        // `occurrencesFrais(type, mois)` in `_footer.php` answers a different
        // question — "how many times does THIS payment charge it?" — and takes
        // the month list. That is the one this port needs, because a payment
        // covers the months the accountant ticked, not the year.
        $calendar = SchoolCalendar::standard();

        self::assertSame(1, BillingCycle::Termly->occurrencesIn([8, 9, 10], $calendar));
        self::assertSame(2, BillingCycle::Termly->occurrencesIn([8, 0], $calendar));
        self::assertSame(3, BillingCycle::Termly->occurrencesIn([8, 0, 3], $calendar));
        self::assertSame(1, BillingCycle::Once->occurrencesIn([8, 9, 10, 11], $calendar));
        self::assertSame(3, BillingCycle::Monthly->occurrencesIn([8, 9, 10], $calendar));

        // At the full year the two questions coincide, which is why reading one
        // for the other looks right until a partial payment arrives.
        self::assertSame(
            ohadaOccurrencesCycle('trimestriel'),
            BillingCycle::Termly->occurrencesIn($calendar->months, $calendar),
        );
        self::assertSame(
            ohadaOccurrencesCycle('mensuel'),
            BillingCycle::Monthly->occurrencesIn($calendar->months, $calendar),
        );
    }

    #[Test]
    public function test_a_month_outside_the_school_year_counts_for_a_monthly_fee_but_not_a_termly_one(): void
    {
        // The asymmetry `occurrencesFrais()` has and does not mention: July is
        // not in the calendar, so it belongs to no term and adds nothing to the
        // term count — but `liste.length` is taken before any filtering, so it
        // is a full month of minerval.
        $calendar = SchoolCalendar::standard();

        self::assertFalse($calendar->bills(6), 'July is not a billed month');
        self::assertNull($calendar->termOf(6));

        self::assertSame(1, BillingCycle::Monthly->occurrencesIn([6], $calendar));
        self::assertSame(1, BillingCycle::Termly->occurrencesIn([6], $calendar));   // the `|| 1` floor
        self::assertSame(4, BillingCycle::Monthly->occurrencesIn([8, 9, 6, 7], $calendar));
        self::assertSame(1, BillingCycle::Termly->occurrencesIn([8, 9, 6, 7], $calendar));
    }

    #[Test]
    public function test_january_is_the_second_term_which_is_what_makes_the_off_by_one_dangerous(): void
    {
        $calendar = SchoolCalendar::standard();

        $january = $calendar->termOf(0);
        self::assertNotNull($january);
        self::assertSame(1, $january->rank(), '0-based: January is in the SECOND term');
        self::assertSame(2, $january->number(), '1-based: term 2');

        // Passing the 0-based rank where a 1-based number is expected asks for
        // the FIRST term — the four-month one — so January would be priced at
        // September's rate. The two are different Terms and cannot be confused.
        self::assertSame(0, Term::fromNumber($january->rank())->rank());
        self::assertFalse($january->equals(Term::fromNumber($january->rank())));
    }

    #[Test]
    public function test_term_labels_match_nomTrimestre(): void
    {
        self::assertSame('1er trimestre', Term::fromRank(0)->label());
        self::assertSame('2e trimestre',  Term::fromRank(1)->label());
        self::assertSame('3e trimestre',  Term::fromRank(2)->label());

        self::assertTrue(
            LegacyFees::sourceContains(
                LegacyFees::FOOTER,
                "return (i === 0 ? '1er' : (i + 1) + 'e') + ' trimestre';",
            ),
            'nomTrimestre() no longer produces the labels this port reproduces.',
        );
    }

    #[Test]
    public function test_a_calendar_refuses_a_value_that_is_not_a_month(): void
    {
        foreach ([12, -1, 99, 'janvier', 1.5, null] as $bad) {
            try {
                SchoolCalendar::of([8, $bad]);
                self::fail('accepted ' . var_export($bad, true) . ' as a month index');
            } catch (\InvalidArgumentException) {
                // expected
            }
        }

        // And it drops a duplicate rather than billing the month twice.
        self::assertSame([8, 9], SchoolCalendar::of([8, 9, 8, '9'])->months);
    }
}
