<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;
use Plugins\SchoolFees\Infrastructure\Persistence\FeeHydrator;
use Plugins\SchoolFees\Tests\Support\SqliteDatabase;

/**
 * The nine tables, applied for real and compared against the legacy DDL.
 *
 * Three of them — `payments`, `payment_types`, `class_fees` — have NO
 * `CREATE TABLE` anywhere in the legacy tree and are reconstructed from ALTER
 * statements and INSERT column lists. For those the test asserts the column SET
 * rather than its ORDER, because physical order is genuinely not determinable:
 * `status` and `recorded_by` are both declared `AFTER edited` by different
 * blocks, and `status` is added by three different files. Claiming an order
 * would be claiming something the sources do not say.
 */
final class SchemaParityTest extends TestCase
{
    private SqliteDatabase $db;

    protected function setUp(): void
    {
        $this->db = SqliteDatabase::migrated(dirname(__DIR__, 2) . '/database/tenant-template');
    }

    protected function tearDown(): void
    {
        $this->db->discard();
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        return array_map(
            static fn (array $r): string => (string) $r['name'],
            $this->db->query("PRAGMA table_info('{$table}')"),
        );
    }

    /** @return array<string, string> column → declared type */
    private function types(string $table): array
    {
        $out = [];
        foreach ($this->db->query("PRAGMA table_info('{$table}')") as $row) {
            $out[(string) $row['name']] = strtoupper((string) $row['type']);
        }

        return $out;
    }

    /** @return list<string> */
    private function indexes(string $table): array
    {
        $names = array_map(
            static fn (array $r): string => (string) $r['name'],
            $this->db->query("PRAGMA index_list('{$table}')"),
        );
        // SQLite auto-creates `sqlite_autoindex_*` for UNIQUE declared inline;
        // only the NAMED ones are this migration's claim.
        $named = array_values(array_filter(
            $names,
            static fn (string $n): bool => ! str_starts_with($n, 'sqlite_autoindex'),
        ));
        sort($named);

        return $named;
    }

    #[Test]
    public function test_all_nine_tables_exist(): void
    {
        $tables = array_map(
            static fn (array $r): string => (string) $r['name'],
            $this->db->query(
                "SELECT name FROM sqlite_master WHERE type = 'table'
                   AND name NOT LIKE 'sqlite_%' ORDER BY name",
            ),
        );

        self::assertSame([
            'class_fees',
            'class_term_fees',
            'class_type_fees',
            'exchange_rates_daily',
            'individual_fees',
            'internat_fees',
            'payment_groups',
            'payment_types',
            'payments',
            'school_currency',
        ], $tables);
    }

    #[Test]
    public function test_the_tables_with_a_real_CREATE_match_it_column_for_column_and_in_order(): void
    {
        // Legacy `CREATE TABLE class_type_fees` (_bootstrap.php:244) plus the
        // ALTER at :247, minus school_id.
        self::assertSame(
            ['id', 'class_level', 'payment_type', 'fee_usd', 'fee_amount', 'fee_currency', 'updated_at'],
            $this->columns('class_type_fees'),
        );

        // Legacy `CREATE TABLE class_term_fees` (_bootstrap.php:183), minus school_id.
        self::assertSame(
            ['id', 'class_level', 'payment_type', 'terme', 'fee_usd', 'updated_at'],
            $this->columns('class_term_fees'),
        );

        // Legacy `CREATE TABLE individual_fees` (_bootstrap.php:492), minus school_id.
        self::assertSame(
            ['id', 'student_id', 'student_name', 'class_level', 'family_id',
             'payment_type', 'fee_usd', 'updated_at'],
            $this->columns('individual_fees'),
        );

        // Legacy `CREATE TABLE internat_fees` (_bootstrap.php:481) plus
        // billing_cycle (:207), minus school_id.
        self::assertSame(
            ['id', 'label', 'class_level', 'fee_usd', 'fee_amount', 'fee_currency',
             'billing_cycle', 'updated_at'],
            $this->columns('internat_fees'),
        );

        // Legacy `CREATE TABLE payment_groups` (_bootstrap.php:281), minus school_id.
        self::assertSame(
            ['id', 'group_id', 'payment_id', 'payment_type', 'seq', 'created_at'],
            $this->columns('payment_groups'),
        );

        // Legacy `CREATE TABLE exchange_rates_daily` (_rates_lib.php:66), minus school_id.
        self::assertSame(
            ['id', 'rate_date', 'rate_cdf', 'rate_ugx', 'source', 'market_cdf',
             'market_ugx', 'set_by', 'set_by_name', 'created_at', 'updated_at'],
            $this->columns('exchange_rates_daily'),
        );
    }

    #[Test]
    public function test_the_reconstructed_tables_have_the_right_column_SET_order_not_claimed(): void
    {
        // `payments` — no CREATE anywhere. Eleven ALTERs attest ten of these;
        // the rest come from the INSERT in addPayment.php. ORDER IS NOT
        // ASSERTED: see the class docblock and the migration's.
        $payments = $this->columns('payments');
        sort($payments);

        self::assertSame([
            'balance', 'currency', 'edited', 'family_batch_id', 'id', 'months',
            'motife', 'payment', 'payment_id', 'payment_method', 'payment_ref',
            'record_state', 'recorded_by', 'recorded_by_name', 'recorded_by_role',
            'school_year', 'status', 'student_id', 'time_inserted',
            'trash_reason', 'trashed_at', 'trashed_by',
        ], $payments);

        // `payment_types` — no CREATE. getPaymentTypes.php SELECTs three of
        // these; two ALTERs attest the others, WITH their positions, so the
        // order IS asserted here.
        self::assertSame(
            ['id', 'label', 'is_default', 'is_individual', 'billing_cycle'],
            $this->columns('payment_types'),
        );

        // `class_fees` — no CREATE. saveClassFee.php's INSERT plus the ALTER.
        self::assertSame(
            ['id', 'class_level', 'fee_usd', 'fee_amount', 'fee_currency', 'updated_at'],
            $this->columns('class_fees'),
        );
    }

    #[Test]
    public function test_no_table_carries_a_tenancy_column(): void
    {
        // One school is one database. A `school_id` surviving the port would
        // make every query need a filter nobody would remember to add, and the
        // legacy's `schools` row is also where the plaintext `admin_password`
        // and `admin_pin` live — not ported either.
        foreach ([
            'payments', 'payment_types', 'payment_groups', 'class_fees',
            'class_type_fees', 'class_term_fees', 'individual_fees',
            'internat_fees', 'exchange_rates_daily',
        ] as $table) {
            foreach ($this->columns($table) as $column) {
                self::assertNotContains(
                    $column,
                    ['school_id', 'tenant_id', 'tenantId'],
                    "{$table} carries a tenancy column",
                );
            }
        }
    }

    #[Test]
    public function test_the_added_unique_keys_exist_because_the_legacy_had_none(): void
    {
        // The headline addition: a receipt number is now unique. See PaymentId
        // for the collision probabilities and what a duplicate did.
        self::assertContains('uq_payment_id', $this->indexes('payments'));

        // And it is enforced, not merely declared.
        $this->seedPayment('1234567890');
        try {
            $this->seedPayment('1234567890');
            self::fail('a duplicate receipt number was accepted');
        } catch (\PDOException $e) {
            self::assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }

        // The other two the legacy compensated for in PHP.
        self::assertContains('uq_class_fee', $this->indexes('class_fees'));
        self::assertContains('uq_payment_type_label', $this->indexes('payment_types'));
    }

    #[Test]
    public function test_the_foreign_key_replaces_the_install_time_collation_alter(): void
    {
        // `fk_pg_payment` is only declarable because `uq_payment_id` exists.
        // The legacy instead ran `ALTER TABLE payment_groups CONVERT TO
        // CHARACTER SET ... COLLATE ...` on every boot to make the join work.
        $this->seedPayment('1234567890');

        $this->db->execute(
            "INSERT INTO payment_groups (group_id, payment_id, payment_type, seq)
             VALUES ('GRP1', '1234567890', 'Minerval', 0)",
        );
        self::assertSame(1, (int) $this->db->queryOne('SELECT COUNT(*) AS n FROM payment_groups')['n']);

        // A membership naming a payment that does not exist is refused.
        try {
            $this->db->execute(
                "INSERT INTO payment_groups (group_id, payment_id, payment_type, seq)
                 VALUES ('GRP2', '9999999999', 'Minerval', 0)",
            );
            self::fail('a group membership for a nonexistent payment was accepted');
        } catch (\PDOException $e) {
            self::assertStringContainsStringIgnoringCase('foreign key', $e->getMessage());
        }
    }

    #[Test]
    public function test_the_money_columns_realise_as_REAL_on_sqlite_which_is_why_the_hydrator_formats(): void
    {
        // The premise of the `%.{scale}F` rule, MEASURED rather than assumed.
        //
        // I expected the declared type to survive as `DECIMAL(15,8)` and SQLite's
        // type affinity to do the damage. It is blunter than that: LetMigrate's
        // SQLiteGrammar compiles `decimal(p,s)` to a literal `REAL` column, so
        // there is no DECIMAL left to be advisory about. Every money column in
        // this schema is a double-precision float on SQLite.
        foreach ([
            ['payments', 'payment'],
            ['payments', 'balance'],
            ['class_type_fees', 'fee_usd'],
            ['class_type_fees', 'fee_amount'],
            ['class_term_fees', 'fee_usd'],
            ['individual_fees', 'fee_usd'],
            ['internat_fees', 'fee_usd'],
            ['class_fees', 'fee_usd'],
            ['exchange_rates_daily', 'rate_cdf'],
            ['exchange_rates_daily', 'rate_ugx'],
        ] as [$table, $column]) {
            self::assertSame('REAL', $this->types($table)[$column], "{$table}.{$column}");
        }

        // So PDO hands back a PHP float, and `(string)` on one is the defect
        // {@see test_a_money_value_round_trips_through_REAL_storage} pins.
        // On MySQL a DECIMAL arrives as a STRING and the same code is a no-op,
        // which is why this is only visible here.
        $this->seedPayment('1234567890', '0.00000001');
        $row = $this->db->queryOne("SELECT payment FROM payments WHERE payment_id = '1234567890'");
        self::assertIsFloat($row['payment'], 'a REAL column comes back as a PHP float');
        self::assertSame('1.0E-8', (string) $row['payment'], 'and (string) on it is an exponent');
    }

    #[Test]
    public function test_a_money_value_round_trips_through_REAL_storage(): void
    {
        // THE TWO FAILURES THIS PINS, both measured:
        //   0.00000001        → (string) gives '1.0E-8' → parser refuses the
        //                       exponent → the amount reads as ZERO
        //   9999999.99999999  → (string) gives '10000000' because PHP's
        //                       `precision` is 14 significant digits
        //
        // Verified to FAIL when FeeHydrator::decimal()'s float branch is
        // reverted to a plain (string) cast.
        foreach ([
            '0.00000001',
            '0.00035714',
            '9999999.99999999',
            '1234567.89012345',
            '0.00000000',
        ] as $i => $amount) {
            $id = str_pad((string) (1000000000 + $i), 10, '0', STR_PAD_LEFT);
            $this->seedPayment($id, $amount);

            $row = $this->db->queryOne(
                'SELECT payment FROM payments WHERE payment_id = :p',
                ['p' => $id],
            );

            self::assertSame(
                $amount,
                Usd::stored(FeeHydrator::decimal($row, 'payment', Usd::SCALE))->toDecimal(),
                "round trip lost {$amount}",
            );
        }
    }

    private function seedPayment(string $paymentId, string $amount = '10.00000000'): void
    {
        $this->db->execute(
            "INSERT INTO payments
                (payment_id, student_id, motife, months, currency, payment_method,
                 payment_ref, payment, balance, edited, status, record_state, time_inserted)
             VALUES
                (:pid, 'STU-1', 'Minerval', '[8]', 'USD', 'cash',
                 '', :amount, '0.00000000', 0, 'active', 'live', '2026-11-08 10:00:00')",
            ['pid' => $paymentId, 'amount' => $amount],
        );
    }
}
