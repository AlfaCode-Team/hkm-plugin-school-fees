<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Ledger;

use Plugins\SchoolFees\Domain\Calendar\SchoolCalendar;
use Plugins\SchoolFees\Domain\Calendar\Term;

/**
 * The months one payment covers. `payments.months`, a JSON array of indices.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * IT IS THE ONLY RECORD OF WHAT WAS PAID FOR, AND IT IS A TEXT COLUMN.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `addPayment.php` takes it from the request as a STRING, checks only that it
 * decodes to an array, and stores the raw text:
 *
 *     $months = trim((string)($body['months'] ?? '[]'));
 *     $monthsDecoded = json_decode($months, true);
 *     if (!is_array($monthsDecoded)) $months = '[]';
 *
 * So `{"a":1}` is an array to `json_decode` and passes; `[13, -1, "janvier",
 * null]` passes untouched; and every reader downstream casts whatever it finds
 * with `(int)`. That is where `'2027-00-01'` came from in
 * `accounting.ohada` — a month index of −1 formatted and then PARSED as
 * December of the previous year, a different exercice.
 *
 * Parsing here is strict and total: a value that is not a month index is
 * DROPPED, with {@see rejected()} naming what was discarded, rather than
 * silently becoming month 0 (January) by way of `(int)`. January is a real
 * month in the school year, so a coerced value is indistinguishable from a
 * deliberate one — which is the whole problem.
 *
 * ORDER IS PRESERVED, duplicates removed. Order carries the sequence the
 * accountant ticked the grid in, which is what a receipt lists. A duplicate
 * would bill a month twice: `occurrencesFrais()` for a monthly fee is
 * `liste.length`, with no de-duplication anywhere, so `[8, 8, 8]` is three
 * months of minerval for one month of schooling. Measured in
 * {@see tests/Unit/PaymentMonthsTest}.
 *
 * MONTHS OUTSIDE THE SCHOOL YEAR ARE KEPT, not dropped. July is a valid month
 * index that the calendar does not bill, and a payment that names it is a
 * data-entry mistake this class must not hide — {@see unbilled()} reports it
 * so the service can refuse, while a stored row stays readable.
 */
final readonly class PaymentMonths
{
    /**
     * @param list<int>   $months
     * @param list<mixed> $rejected
     */
    private function __construct(
        public array $months,
        public array $rejected,
    ) {}

    public static function none(): self
    {
        return new self([], []);
    }

    /** @param iterable<mixed> $values */
    public static function of(iterable $values): self
    {
        $months   = [];
        $rejected = [];

        foreach ($values as $raw) {
            $month = self::monthIndex($raw);

            if ($month === null) {
                $rejected[] = $raw;
                continue;
            }

            if (! in_array($month, $months, true)) {
                $months[] = $month;
            }
        }

        return new self($months, $rejected);
    }

    /**
     * Read the stored JSON text.
     *
     * Everything unreadable — null, '', malformed JSON, a JSON object, a JSON
     * scalar — yields no months rather than throwing. One corrupt row must not
     * make a pupil's history unreadable, and "this payment names no months" is
     * the honest reading of a column that does not say.
     */
    public static function stored(?string $json): self
    {
        if ($json === null || trim($json) === '') {
            return self::none();
        }

        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            return new self([], [$json]);
        }

        // `array_values` because `{"a":1}` decodes to an associative array and
        // `json_decode(..., true)` makes no distinction — exactly the input
        // `addPayment.php`'s `is_array()` check lets through.
        return self::of(array_values($decoded));
    }

    /** The JSON to store. Always a JSON array, never an object. */
    public function toJson(): string
    {
        return json_encode($this->months, JSON_THROW_ON_ERROR);
    }

    /** @return list<int> */
    public function toArray(): array
    {
        return $this->months;
    }

    public function count(): int
    {
        return count($this->months);
    }

    public function isEmpty(): bool
    {
        return $this->months === [];
    }

    /** @return list<mixed> values that were not month indices and were dropped */
    public function rejected(): array
    {
        return $this->rejected;
    }

    /**
     * Months that are valid indices but outside the school's billing calendar.
     *
     * @return list<int>
     */
    public function unbilled(SchoolCalendar $calendar): array
    {
        return array_values(array_filter(
            $this->months,
            static fn (int $m): bool => ! $calendar->bills($m),
        ));
    }

    /** @return list<Term> the distinct terms these months touch, in order */
    public function terms(SchoolCalendar $calendar): array
    {
        return $calendar->termsCovering($this->months);
    }

    public function includes(int $month): bool
    {
        return in_array($month, $this->months, true);
    }

    /**
     * A month index, or null when the value is not one.
     *
     * Accepts an int and a string of digits. REFUSES a float, a bool, null, and
     * a numeric string with anything else in it — `'8.5'`, `'8 '`, `'+8'`,
     * `'0x8'` — because every one of those reaches `(int)` as 8 or 0 in the
     * legacy, and 0 is January.
     */
    private static function monthIndex(mixed $raw): ?int
    {
        if (is_bool($raw) || $raw === null) {
            return null;
        }

        if (is_int($raw)) {
            return ($raw >= 0 && $raw <= 11) ? $raw : null;
        }

        if (is_string($raw) && preg_match('/\A(0|[1-9][0-9]?)\z/', $raw) === 1) {
            $month = (int) $raw;

            return ($month >= 0 && $month <= 11) ? $month : null;
        }

        return null;
    }
}
