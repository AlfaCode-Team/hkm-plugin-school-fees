<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\Tests\Support\FeeReadWorld;
use Plugins\SchoolFees\Tests\Support\FrozenClock;
use Plugins\SchoolFees\Tests\Support\SqliteDatabase;
use Plugins\SchoolFees\Application\Services\FeeService;

/**
 * The fee-configuration read model: the grid the four-level precedence is
 * built from, and the proof that its USD column is the resolver's own answer.
 */
final class ScheduleReadTest extends TestCase
{
    private SqliteDatabase $db;
    private FeeService $service;

    protected function setUp(): void
    {
        $this->db      = FeeReadWorld::db();
        $this->service = FeeReadWorld::service($this->db, new FrozenClock(FeeReadWorld::TODAY), []);

        FeeReadWorld::seedConfiguration($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->discard();
    }

    /** @return array<string,mixed> the row for one class and type */
    private function row(array $schedule, string $classLevel, string $type): array
    {
        foreach ($schedule['rows'] as $row) {
            if ($row['class_level'] === $classLevel && $row['payment_type'] === $type) {
                return $row;
            }
        }

        self::fail("no schedule row for [{$classLevel} / {$type}]");
    }

    public function test_the_usd_column_is_the_resolvers_own_answer_for_every_configured_row(): void
    {
        $schedule = $this->service->schedule()->toArray();

        // The grid must not be a second place that prices a fee. For each
        // configured class-level row, ask the RESOLVER for the same class and
        // type with no pupil and no term, and require the same figure.
        foreach ($schedule['rows'] as $row) {
            if ($row['class_level'] === '__global__' || ! $row['configured']) {
                continue;
            }

            $amount = $this->service->feeFor('', $row['class_level'], $row['payment_type'], null)->toArray()['amount'];

            self::assertSame(
                $amount,
                $row['amount_usd'],
                "grid and resolver disagree for [{$row['class_level']} / {$row['payment_type']}]",
            );
        }
    }

    public function test_a_franc_price_is_converted_at_the_day_rate_and_a_stale_mirror_never_wins(): void
    {
        $row = $this->row($this->service->schedule()->toArray(), '5eme B', 'Minerval');

        // 40 000 CDF at the day's 2 800: 14.28571429. The stored USD mirror of
        // 12.90322581 is the figure a rate of 3 100 would have produced — stale.
        self::assertSame('40000.0000', $row['native_amount']);
        self::assertSame('CDF', $row['native_currency']);
        self::assertSame('14.28571429', $row['amount_usd']);
        self::assertTrue($row['mirror_stale'], 'the drift is reported…');
        self::assertSame('14.28571429', $this->service->feeFor('', '5eme B', 'Minerval', null)->toArray()['amount'], '…and the resolver still uses the native amount');
    }

    public function test_a_usd_only_row_has_no_native_amount_and_no_drift(): void
    {
        $row = $this->row($this->service->schedule()->toArray(), '6eme A', 'Minerval');

        self::assertNull($row['native_amount']);
        self::assertNull($row['native_currency']);
        self::assertSame('10.00000000', $row['amount_usd']);
        self::assertFalse($row['mirror_stale']);
    }

    public function test_the_school_wide_price_is_listed_under_its_storage_key(): void
    {
        $row = $this->row($this->service->schedule()->toArray(), '__global__', 'Uniforme');

        // The sentinel is passed through verbatim; the page words it.
        self::assertSame('20.00000000', $row['amount_usd']);
        self::assertTrue($row['configured']);
    }

    public function test_the_fee_types_say_how_each_is_billed(): void
    {
        $types = $this->service->schedule()->toArray()['fee_types'];
        $byLabel = [];
        foreach ($types as $t) {
            $byLabel[$t['label']] = $t;
        }

        self::assertSame('mensuel', $byLabel['Minerval']['billing_cycle']);
        self::assertTrue($byLabel['Minerval']['is_default']);
        self::assertSame('unique', $byLabel['Uniforme']['billing_cycle']);
        self::assertFalse($byLabel['Uniforme']['is_default']);
    }

    public function test_the_rate_is_the_one_the_prices_were_converted_at_and_it_says_where_it_came_from(): void
    {
        $schedule = $this->service->schedule()->toArray();

        self::assertSame('2026-11-15', $schedule['as_of']);
        self::assertSame('2026-11-15', $schedule['rate']['date']);
        self::assertSame('2800.0000', $schedule['rate']['cdf']);
        self::assertSame('set', $schedule['rate']['provenance']);
    }

    public function test_with_no_rate_ever_set_the_defaults_are_flagged_not_hidden(): void
    {
        $this->db->execute('DELETE FROM exchange_rates_daily');

        $rate = $this->service->schedule()->toArray()['rate'];

        self::assertSame('default', $rate['provenance']);
    }

    public function test_the_schedule_holds_no_pupil_data(): void
    {
        $serialized = json_encode($this->service->schedule()->toArray(), JSON_THROW_ON_ERROR);

        foreach (['student', 'pupil', 'pass', 'password'] as $absent) {
            self::assertStringNotContainsString($absent, strtolower($serialized));
        }
    }
}
