<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\API\DTO\PaymentLedgerPageView;
use Plugins\SchoolFees\Application\Services\FeeService;
use Plugins\SchoolFees\Tests\Support\FeeReadWorld;
use Plugins\SchoolFees\Tests\Support\FrozenClock;
use Plugins\SchoolFees\Tests\Support\SqliteDatabase;

/**
 * The payments ledger's READ model, against the real migrated schema.
 *
 * The rows are written by the real write path (FeeReadWorld::seedLedger), so
 * what these tests read is what the service stores, not a hand-typed table.
 */
final class LedgerReadTest extends TestCase
{
    private SqliteDatabase $db;
    private FrozenClock $clock;
    private FeeService $service;

    protected function setUp(): void
    {
        $this->db      = FeeReadWorld::db();
        $this->clock   = new FrozenClock(FeeReadWorld::TODAY);
        $this->service = FeeReadWorld::service($this->db, $this->clock, [
            '1000000001', '1000000002', '1000000003', '1000000004',
        ]);

        FeeReadWorld::seedConfiguration($this->db);
        FeeReadWorld::seedLedger($this->service, $this->clock);
    }

    protected function tearDown(): void
    {
        $this->db->discard();
    }

    /** @param array<string,mixed> $filters */
    private function ids(array $filters = [], int $page = 1): array
    {
        return array_map(
            static fn (array $r): string => $r['payment_id'],
            $this->service->ledger($filters, $page)->toArray()['rows'],
        );
    }

    // ── what the list shows, and what it keeps out of sight ──────────────────

    public function test_the_list_shows_live_payments_newest_first_and_not_the_bin(): void
    {
        self::assertSame(['1000000003', '1000000002', '1000000001'], $this->ids());
    }

    public function test_the_bin_is_reachable_by_asking_for_it(): void
    {
        self::assertSame(['1000000004'], $this->ids(['state' => 'trashed']));
    }

    public function test_an_unknown_state_falls_back_to_live_rather_than_showing_everything(): void
    {
        self::assertSame(['1000000003', '1000000002', '1000000001'], $this->ids(['state' => 'everything']));
    }

    public function test_the_row_carries_exactly_the_narrow_fields_and_none_of_the_sensitive_ones(): void
    {
        $page = $this->service->ledger(['state' => 'live'])->toArray();

        // The complete key set, asserted as a whole so a field added later
        // fails here and has to be argued for, rather than arriving silently.
        self::assertSame(
            [
                'payment_id', 'student_id', 'fee_type', 'school_year', 'amount', 'currency',
                'method', 'reference', 'received_at', 'status', 'record_state', 'recorded_by_name',
            ],
            array_keys($page['rows'][0]),
        );

        // The printed balance is a figure on a slip, not what a pupil owes; the
        // trash reason is a staff note; the recorder id is a login handle. None
        // belong in a list read over a lobby counter. This plugin reads no
        // credential column at all: `staff.pass` lives in another table.
        $serialized = json_encode($page, JSON_THROW_ON_ERROR);
        foreach (['printed_balance', 'trash_reason', 'recorded_by', 'family_batch_id', 'pass', 'password', 'pass_hash'] as $absent) {
            self::assertStringNotContainsString('"' . $absent . '"', $serialized);
        }
    }

    public function test_the_amount_is_an_exact_decimal_string_not_a_float(): void
    {
        $byId = [];
        foreach ($this->service->ledger(['state' => 'live'])->toArray()['rows'] as $r) {
            $byId[$r['payment_id']] = $r;
        }

        self::assertSame('14.28571429', $byId['1000000002']['amount']);
        self::assertIsString($byId['1000000002']['amount']);
        self::assertSame('CDF', $byId['1000000002']['currency']);
        self::assertSame('VIR-778', $byId['1000000002']['reference']);
    }

    // ── filters ──────────────────────────────────────────────────────────────

    public function test_the_status_filter_narrows_and_all_does_not(): void
    {
        // Archive one row directly: the archive flow belongs to another plugin,
        // so the test sets the column the filter reads and nothing else.
        $this->db->execute("UPDATE payments SET status = 'archived' WHERE payment_id = '1000000001'");

        self::assertSame(['1000000001'], $this->ids(['status' => 'archived']));
        self::assertSame([], $this->ids(['status' => 'cancelled']));
        self::assertCount(3, $this->ids(['status' => 'all']));
        self::assertCount(3, $this->ids(['status' => 'nonsense']), 'an unknown status is "all", not a guess');
    }

    public function test_a_day_range_is_inclusive_of_both_whole_days(): void
    {
        self::assertSame(['1000000002'], $this->ids(['from' => '2026-10-02', 'to' => '2026-10-02']));
        self::assertSame(
            ['1000000003', '1000000002'],
            $this->ids(['from' => '2026-10-01', 'to' => '2026-11-03']),
        );
    }

    public function test_a_date_that_is_not_a_real_day_is_ignored_not_guessed(): void
    {
        // 2026-02-30 would silently become 2026-03-02 in a loose parser.
        self::assertCount(3, $this->ids(['from' => '2026-02-30']));
        self::assertCount(3, $this->ids(['from' => 'yesterday']));
    }

    public function test_the_school_year_filter_matches_exactly(): void
    {
        self::assertSame(['1000000001'], $this->ids(['school_year' => '2025-2026']));
        self::assertSame(['1000000003', '1000000002'], $this->ids(['school_year' => '2026-2027']));
    }

    public function test_search_matches_the_receipt_the_pupil_and_the_reference(): void
    {
        self::assertSame(['1000000002'], $this->ids(['q' => '1000000002']));
        self::assertSame(['1000000003'], $this->ids(['q' => 'STU-3']));
        self::assertSame(['1000000002'], $this->ids(['q' => 'VIR-778']));
        self::assertSame([], $this->ids(['q' => 'nobody-here']));
    }

    public function test_a_percent_or_underscore_in_the_search_is_a_literal(): void
    {
        // Unescaped, "%" matches every receipt and reads as a search that found
        // everything relevant. "_" is LIKE's single-character wildcard.
        self::assertSame([], $this->ids(['q' => '%']));
        self::assertSame([], $this->ids(['q' => '_']));
    }

    // ── paging ───────────────────────────────────────────────────────────────

    public function test_the_total_counts_the_same_predicate_as_the_rows(): void
    {
        $page = $this->service->ledger(['status' => 'all'], 1);

        self::assertSame(3, $page->total);
        self::assertCount(3, $page->rows);
    }

    public function test_the_page_reports_the_clamped_size_it_actually_served(): void
    {
        self::assertSame(100, $this->service->ledger([], 1, 5000)->perPage);
        self::assertSame(1, $this->service->ledger([], 1, 0)->perPage);
        self::assertSame(1, $this->service->ledger([], -4)->page);
    }

    public function test_paging_walks_the_whole_list_and_says_when_it_ends(): void
    {
        $first = $this->service->ledger([], 1, 2);
        self::assertInstanceOf(PaymentLedgerPageView::class, $first);
        self::assertCount(2, $first->rows);
        self::assertTrue($first->hasMore());

        $last = $this->service->ledger([], 2, 2);
        self::assertCount(1, $last->rows);
        self::assertFalse($last->hasMore());
        self::assertSame('1000000001', $last->rows[0]->paymentId);
    }
}
