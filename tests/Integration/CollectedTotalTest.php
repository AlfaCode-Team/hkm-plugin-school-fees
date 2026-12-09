<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\Domain\Entities\Payment;
use Plugins\SchoolFees\Domain\Ledger\CollectedTotal;
use Plugins\SchoolFees\Infrastructure\Persistence\FeeHydrator;
use Plugins\SchoolFees\Infrastructure\Persistence\PaymentRepository;
use Plugins\SchoolFees\Tests\Support\SqliteDatabase;

/**
 * The total collected — the figure `school.expenses` gates spending on — run
 * BOTH the legacy's ways and this port's, against the same rows.
 *
 * The legacy's two queries are reproduced VERBATIM (minus `school_id`, which
 * this schema does not have) so the comparison is against the SQL that ships,
 * not against a description of it:
 *
 *   `accounter_dash.php:29`     SUM(CAST(payment AS DECIMAL(10,2)))
 *                               WHERE (status IS NULL OR status='active')
 *                                 AND record_state <> 'trashed'
 *                                 AND motife NOT IN (<individual types>)
 *
 *   `api/_expense_lib.php:124`  COALESCE(SUM(CAST(payment AS DECIMAL(18,4))), 0)
 *                               WHERE (status IS NULL OR status NOT IN ('deleted','cancelled'))
 *                                 AND (record_state IS NULL OR record_state <> 'trashed')
 *
 * SQLite does not implement `CAST(x AS DECIMAL(p,s))` the way MySQL does — it
 * ignores the precision — so the PRECISION half of the divergence is
 * demonstrated in PHP, where the arithmetic is visible, and the FILTER half is
 * demonstrated in SQL, where it is faithful. Each is labelled.
 */
final class CollectedTotalTest extends TestCase
{
    private SqliteDatabase $db;

    protected function setUp(): void
    {
        $this->db = SqliteDatabase::migrated(dirname(__DIR__, 2) . '/database/tenant-template');

        $this->db->execute(
            "INSERT INTO payment_types (label, is_default, is_individual, billing_cycle)
             VALUES ('Minerval', 1, 0, 'mensuel'),
                    ('Parascolaire', 0, 1, 'mensuel')",
        );
    }

    protected function tearDown(): void
    {
        $this->db->discard();
    }

    private function seed(
        string $id,
        string $amount,
        string $status = 'active',
        string $state = 'live',
        string $type = 'Minerval',
    ): void {
        $this->db->execute(
            "INSERT INTO payments
                (payment_id, student_id, motife, months, currency, payment_method,
                 payment_ref, payment, balance, edited, status, record_state, time_inserted)
             VALUES (:pid, 'STU-1', :type, '[8]', 'USD', 'cash', '',
                     :amount, '0.00000000', 0, :status, :state, '2026-11-08 10:00:00')",
            ['pid' => $id, 'type' => $type, 'amount' => $amount, 'status' => $status, 'state' => $state],
        );
    }

    /** `accounter_dash.php:29`, verbatim minus school_id. */
    private function dashboardTotal(): float
    {
        $individual = array_map(
            static fn (array $r): string => (string) $r['label'],
            $this->db->query('SELECT label FROM payment_types WHERE is_individual = 1'),
        );

        $exclusion = '';
        if ($individual !== []) {
            $quoted    = implode(',', array_map(
                static fn (string $l): string => "'" . str_replace("'", "''", $l) . "'",
                $individual,
            ));
            $exclusion = " AND (motife IS NULL OR motife NOT IN ({$quoted}))";
        }

        $row = $this->db->queryOne(
            "SELECT SUM(CAST(payment AS DECIMAL(10,2))) AS tot FROM payments
              WHERE (status IS NULL OR status = 'active')
                AND record_state <> 'trashed'" . $exclusion,
        );

        return (float) ($row['tot'] ?? 0);
    }

    /** `api/_expense_lib.php:124`, verbatim minus school_id. */
    private function treasuryTotal(): float
    {
        $row = $this->db->queryOne(
            "SELECT COALESCE(SUM(CAST(payment AS DECIMAL(18,4))), 0) AS tot FROM payments
              WHERE (status IS NULL OR status NOT IN ('deleted', 'cancelled'))
                AND (record_state IS NULL OR record_state <> 'trashed')",
        );

        return (float) ($row['tot'] ?? 0);
    }

    private function portTotal(): CollectedTotal
    {
        return CollectedTotal::fromRows((new PaymentRepository($this->db))->collectedRows());
    }

    #[Test]
    public function test_the_filter_divergence_measured_the_dashboard_reports_less_than_the_ceiling(): void
    {
        $this->seed('1000000001', '100.00000000');                            // active
        $this->seed('1000000002', '200.00000000', status: 'archived');        // a past year
        $this->seed('1000000003', '400.00000000', type: 'Parascolaire');      // an is_individual type
        $this->seed('1000000004', '800.00000000', status: 'cancelled');       // reversed
        $this->seed('1000000005', '1600.00000000', state: 'trashed');         // binned

        // The treasury: everything but cancelled and binned → 100+200+400 = 700.
        self::assertSame(700.0, $this->treasuryTotal());

        // The dashboard: active only, and no individual types → 100.
        self::assertSame(100.0, $this->dashboardTotal());

        // SEVEN HUNDRED AGAINST ONE HUNDRED, on identical rows. The head
        // teacher's "Total encaissé" is the second figure; the spending ceiling
        // is the first. `exp_treasury()` fixed the archived-payments bug and
        // recorded what it cost — "One school read as $58 collected against
        // $99,038 actually taken in, which silently refused every expense above
        // fifty dollars" — in ONE of the two places.
        self::assertSame(600.0, $this->treasuryTotal() - $this->dashboardTotal());

        // This port has one answer, and it is the treasury's.
        $port = $this->portTotal();
        self::assertSame('700.00000000', $port->total->toDecimal());
        self::assertSame(3, $port->payments);
        self::assertSame(2, $port->excluded);
    }

    #[Test]
    public function test_the_precision_divergence_a_cast_rounds_every_row_before_adding_it(): void
    {
        // Payments are stored to EIGHT places because a franc amount divided by
        // a rate does not land on a cent: 1 CDF at 2 800 is $0.00035714.
        // `CAST(... AS DECIMAL(10,2))` rounds each row to the cent FIRST.
        //
        // Demonstrated in PHP because SQLite ignores a CAST's precision; on
        // MySQL the SQL would do exactly this.
        $amounts = [];
        for ($i = 0; $i < 1_000; $i++) {
            $amounts[] = '0.00035714';
        }

        $atTwoPlaces = 0.0;
        foreach ($amounts as $a) {
            $atTwoPlaces += round((float) $a, 2);
        }

        $atFourPlaces = 0.0;
        foreach ($amounts as $a) {
            $atFourPlaces += round((float) $a, 4);
        }

        $exact = 0;
        foreach ($amounts as $a) {
            $exact += (int) str_replace('.', '', $a);   // scale-8 integer units
        }

        // A thousand single-franc payments.
        self::assertSame('0.35714000', sprintf('%.8F', $exact / 100_000_000));
        // The dashboard's DECIMAL(10,2) loses ALL of it: each row rounds to 0.
        self::assertSame(0.0, $atTwoPlaces);
        // The treasury's DECIMAL(18,4) keeps most of it, and still not all.
        self::assertSame('0.40000000', sprintf('%.8F', $atFourPlaces));

        // So the two legacy readings of a thousand francs taken in are $0.00
        // and $0.40, and the true figure is $0.35714. Neither is the sum of
        // what was received.
        self::assertNotSame($exact / 100_000_000, $atTwoPlaces);
        self::assertNotSame($exact / 100_000_000, $atFourPlaces);
    }

    #[Test]
    public function test_the_port_sums_a_thousand_franc_payments_exactly(): void
    {
        for ($i = 0; $i < 1_000; $i++) {
            $this->seed(str_pad((string) (2000000000 + $i), 10, '0', STR_PAD_LEFT), '0.00035714');
        }

        $port = $this->portTotal();

        self::assertSame('0.35714000', $port->total->toDecimal());
        self::assertSame(1_000, $port->payments);
    }

    #[Test]
    public function test_the_row_rule_and_the_entity_rule_agree_over_every_combination(): void
    {
        // `CollectedTotal::rowCounts()` works on raw column values so the big
        // query need not hydrate an entity per row;
        // `Payment::countsAsCollected()` works on the entity. Two statements of
        // one rule, so they are checked against each other exhaustively rather
        // than trusted to stay in step.
        $statuses = ['active', 'archived', 'deleted', 'cancelled', 'DELETED', '  cancelled  ', '', 'unknown'];
        $states   = ['live', 'trashed', 'TRASHED', '  live  ', ''];

        $compared = 0;

        foreach ($statuses as $status) {
            foreach ($states as $state) {
                $payment = FeeHydrator::payment([
                    'id'            => 1,
                    'payment_id'    => '1000000001',
                    'student_id'    => 'STU-1',
                    'motife'        => 'Minerval',
                    'months'        => '[8]',
                    'payment'       => '10.00000000',
                    'balance'       => '0.00000000',
                    'currency'      => 'USD',
                    'status'        => $status,
                    'record_state'  => $state,
                    'time_inserted' => '2026-11-08 10:00:00',
                ]);

                self::assertSame(
                    CollectedTotal::rowCounts($status, $state),
                    $payment->countsAsCollected(),
                    sprintf('status=%s state=%s', var_export($status, true), var_export($state, true)),
                );
                $compared++;
            }
        }

        self::assertSame(40, $compared);
    }

    #[Test]
    public function test_an_empty_ledger_is_zero_and_distinguishable_from_an_all_binned_one(): void
    {
        $empty = $this->portTotal();
        self::assertSame('0.00000000', $empty->total->toDecimal());
        self::assertSame(0, $empty->payments);
        self::assertSame(0, $empty->excluded);

        $this->seed('1000000001', '100.00000000', state: 'trashed');
        $binned = $this->portTotal();
        self::assertSame('0.00000000', $binned->total->toDecimal());
        self::assertSame(0, $binned->payments);
        self::assertSame(1, $binned->excluded, 'the same total, a different situation');

        // `exp_treasury()` cannot tell these apart, and worse, it reports the
        // SAME zero when its query THROWS — "treated as zero, which blocks
        // spending". Here a failed read throws out of the repository.
        self::assertSame(0.0, $this->treasuryTotal());
    }

    #[Test]
    public function test_the_IS_NULL_guards_in_both_legacy_queries_are_unreachable_and_only_one_of_them_matters(): void
    {
        // MEASURED, and not what the SQL suggests. Both legacy queries open
        // with `status IS NULL OR ...`, which reads as careful handling of rows
        // written before the column existed. But the ALTER that adds it is
        //
        //     ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'active'
        //
        // so every pre-existing row got 'active' and the column cannot hold
        // NULL. The guard is unreachable on any database that ran the ALTER —
        // which is every database, because `_bootstrap.php` runs it on boot.
        // Same for `record_state`: NOT NULL DEFAULT 'live'.
        //
        // This port keeps both columns NOT NULL, so the constraint is enforced
        // rather than merely declared:
        try {
            $this->db->execute(
                "INSERT INTO payments
                    (payment_id, student_id, motife, months, currency, payment_method,
                     payment_ref, payment, balance, edited, status, record_state, time_inserted)
                 VALUES ('1000000009', 'STU-1', 'Minerval', '[8]', 'USD', 'cash', '',
                         '50.00000000', '0.00000000', 0, NULL, 'live', '2026-11-08 10:00:00')",
            );
            self::fail('a NULL status was accepted');
        } catch (\PDOException $e) {
            self::assertStringContainsStringIgnoringCase('not null', $e->getMessage());
        }

        // WHY ONE GUARD WOULD HAVE MATTERED AND THE OTHER WOULD NOT, if the
        // column ever did hold NULL — because the two queries differ on
        // `record_state`:
        //
        //   exp_treasury()       (record_state IS NULL OR record_state <> 'trashed')
        //   accounter_dash.php   record_state <> 'trashed'
        //
        // `NULL <> 'trashed'` is NULL, not true, so the unguarded form EXCLUDES
        // the row. The dashboard would drop a payment the ceiling counted —
        // a fourth way for the two figures to disagree, latent, and guarded
        // against on one side only. Demonstrated on this schema with a
        // three-valued comparison the engine evaluates the same way:
        $nullIsNotTrashed = $this->db->queryOne(
            "SELECT (NULL <> 'trashed') AS guarded, (NULL IS NULL) AS unguarded",
        );
        self::assertNull($nullIsNotTrashed['guarded'], "NULL <> 'trashed' is NULL, not true");
        self::assertSame(1, (int) $nullIsNotTrashed['unguarded']);

        // And this port's reading of a status it does not recognise: counted,
        // because only 'deleted' and 'cancelled' are reversals. An unknown
        // value is money the school received under a label nobody has defined.
        $this->seed('1000000010', '50.00000000', status: 'unknown');
        self::assertSame('50.00000000', $this->portTotal()->total->toDecimal());
        self::assertTrue(CollectedTotal::rowCounts('unknown', 'live'));
    }

    #[Test]
    public function test_the_hydrator_reads_an_empty_status_as_active(): void
    {
        // The column is NOT NULL, but a legacy row can hold '' — the ALTER's
        // DEFAULT only applies to rows it created. Reading '' as 'active' is
        // the right call: both legacy queries treat a non-reversal status as
        // collected, and `''` is not a reversal.
        $this->seed('1000000011', '50.00000000', status: '');

        $row = $this->db->queryOne("SELECT * FROM payments WHERE payment_id = '1000000011'");
        self::assertSame('active', FeeHydrator::payment($row)->status());
        self::assertTrue(FeeHydrator::payment($row)->countsAsCollected());
        self::assertSame('50.00000000', $this->portTotal()->total->toDecimal());
    }
}
