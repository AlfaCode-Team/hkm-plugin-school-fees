<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\Domain\Calendar\SchoolCalendar;
use Plugins\SchoolFees\Domain\Fees\BillingCycle;
use Plugins\SchoolFees\Domain\Ledger\PaymentMonths;

/**
 * `payments.months` — the only record of what a payment was for, stored as
 * unvalidated request text.
 */
final class PaymentMonthsTest extends TestCase
{
    #[Test]
    public function test_the_legacy_validation_accepts_a_json_object_and_this_one_does_not_lose_it(): void
    {
        // `addPayment.php`:
        //     $monthsDecoded = json_decode($months, true);
        //     if (!is_array($monthsDecoded)) $months = '[]';
        //
        // `json_decode('{"a":1}', true)` is an ARRAY, so the check passes and
        // the object is stored verbatim. Reproduce the legacy's own test:
        self::assertIsArray(json_decode('{"a":1}', true));

        // Read back, its values are taken — `array_values` — rather than the
        // whole thing being discarded or its keys mistaken for months.
        self::assertSame([1], PaymentMonths::stored('{"a":1}')->toArray());

        // And a month index hiding in an object's values is still found, which
        // is what a legacy row written through that path looks like.
        self::assertSame([8, 9], PaymentMonths::stored('{"x":8,"y":9}')->toArray());
    }

    #[Test]
    public function test_a_value_that_is_not_a_month_is_dropped_and_named_rather_than_coerced_to_january(): void
    {
        // Every one of these reaches `(int)` in the legacy as 0 — which is
        // JANUARY, a real billed month — so a coerced value is
        // indistinguishable from a deliberate one.
        $months = PaymentMonths::of(['janvier', null, true, false, '', '8.5', '0x8', [], 12, -1, 99]);

        self::assertSame([], $months->toArray());
        self::assertCount(11, $months->rejected());

        // The legacy's coercion, for comparison, on the same input:
        $coerced = array_map(static fn (mixed $v): int => is_array($v) ? 0 : (int) $v,
            ['janvier', null, true, false, '', '8.5', '0x8', 12, -1]);
        self::assertSame([0, 0, 1, 0, 0, 8, 0, 12, -1], $coerced);
        self::assertContains(0, $coerced, 'the legacy turns six of these into January');
    }

    #[Test]
    public function test_a_month_index_of_minus_one_is_refused_here_because_of_what_it_did_downstream(): void
    {
        // `ohadaMoisVersDate(-1, 2026)` formats '2027-00-01', which PARSES to
        // 2026-12-01 — a whole year and a different exercice. Measured in
        // accounting.ohada. The index never reaches that code from here.
        self::assertSame([], PaymentMonths::of([-1])->toArray());
        self::assertSame([-1], PaymentMonths::of([-1])->rejected());

        // And the parse that makes it dangerous, reproduced so the reason is
        // not just an assertion about another module.
        $d = \DateTimeImmutable::createFromFormat('Y-m-d', '2027-00-01');
        self::assertInstanceOf(\DateTimeImmutable::class, $d, 'createFromFormat returns an OBJECT, not false');
        self::assertSame('2026-12-01', $d->format('Y-m-d'));
    }

    #[Test]
    public function test_a_duplicated_month_would_be_billed_twice_so_it_is_dropped(): void
    {
        $calendar = SchoolCalendar::standard();

        // `occurrencesFrais()` for a monthly fee is `liste.length`, with no
        // de-duplication anywhere in the chain. So [8,8,8] is three months of
        // minerval for one month of schooling.
        self::assertSame(3, BillingCycle::Monthly->occurrencesIn([8, 8, 8], $calendar));

        // Parsed here, the duplicate is gone before it can be counted.
        self::assertSame([8], PaymentMonths::of([8, 8, 8])->toArray());
        self::assertSame(
            1,
            BillingCycle::Monthly->occurrencesIn(PaymentMonths::of([8, 8, 8])->toArray(), $calendar),
        );
    }

    #[Test]
    public function test_order_is_preserved_because_a_receipt_lists_the_months_as_ticked(): void
    {
        self::assertSame([0, 8, 3], PaymentMonths::of([0, 8, 3])->toArray());
        self::assertSame([8, 0, 3], PaymentMonths::of([8, 0, 3])->toArray());
    }

    #[Test]
    public function test_an_unreadable_stored_value_yields_no_months_and_does_not_throw(): void
    {
        foreach ([null, '', '   ', 'not json', '42', '"8"', 'null', 'true'] as $stored) {
            $months = PaymentMonths::stored($stored);
            self::assertSame([], $months->toArray(), var_export($stored, true));
        }

        // A readable JSON array of nothing is distinguishable from garbage: the
        // first names nothing rejected, the second names what it could not read.
        self::assertSame([], PaymentMonths::stored('[]')->rejected());
        self::assertSame(['not json'], PaymentMonths::stored('not json')->rejected());
    }

    #[Test]
    public function test_a_month_outside_the_school_year_is_kept_and_reported_not_silently_dropped(): void
    {
        $calendar = SchoolCalendar::standard();
        $months   = PaymentMonths::of([8, 6, 7]);

        // July and August are valid month indices the school does not bill.
        // Keeping them means the service can refuse the payment and say why;
        // dropping them would silently accept it for September alone.
        self::assertSame([8, 6, 7], $months->toArray());
        self::assertSame([6, 7], $months->unbilled($calendar));
        self::assertSame([], PaymentMonths::of([8, 9])->unbilled($calendar));
    }

    #[Test]
    public function test_round_trips_through_json_as_an_array_never_an_object(): void
    {
        self::assertSame('[8,9,10]', PaymentMonths::of([8, 9, 10])->toJson());
        self::assertSame('[]', PaymentMonths::none()->toJson());
        // An object read in comes back out as an array.
        self::assertSame('[8,9]', PaymentMonths::stored('{"x":8,"y":9}')->toJson());
    }

    #[Test]
    public function test_the_terms_a_payment_covers_are_deducible_from_the_months_alone(): void
    {
        $calendar = SchoolCalendar::standard();

        $numbers = array_map(
            static fn ($t): int => $t->number(),
            PaymentMonths::of([8, 9, 0, 4])->terms($calendar),
        );

        self::assertSame([1, 2, 3], $numbers);
        self::assertSame([1], array_map(
            static fn ($t): int => $t->number(),
            PaymentMonths::of([8, 9, 10, 11])->terms($calendar),
        ));
    }
}
