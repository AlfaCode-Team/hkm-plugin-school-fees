<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * A price per class, type AND term — for a school that charges differently for
 * the four-month first term.
 *
 * Transcribed from the legacy `CREATE TABLE IF NOT EXISTS class_term_fees`
 * (`accounter/_bootstrap.php:183`), minus `school_id` and with that column
 * dropped from the front of `uq_ctf` and `idx_ctf_type`. Legacy columns: 7.
 * Here: 6.
 *
 * The unique is named `uq_class_term_fees`, not the legacy's `uq_ctf`:
 * `class_type_fees` already uses that name, and in SQLite an index name is
 * unique per DATABASE, so this one was SILENTLY SKIPPED — the migration
 * reported success and the table had no unique constraint at all. See
 * `2026_11_30_000001_repair_skipped_fee_indexes` for the databases that
 * already ran this file.
 *
 * The legacy's own account of why it is a table and not three columns is kept,
 * because it is also the rule for reading it: *"only per-term fees need it, and
 * a fee with no rows here simply uses its single class_type_fees amount for all
 * three terms — which is exactly how it behaved before this existed."* So an
 * ABSENT row is not zero. It means "ask class_type_fees", and the resolver's
 * `isset()` is what expresses that.
 *
 * `terme` IS 1-BASED HERE AND 0-BASED EVERYWHERE ELSE.
 *
 * This column stores 1, 2, 3 — both resolvers take `$terme`/`terme` as 1-based
 * and index straight into it. But `trimestreDuMois()` in `_footer.php` returns
 * a 0-BASED rank, and `nomTrimestre(i)` labels `i === 0` as "1er trimestre".
 * Any code that derives a term from a month and then looks it up here must add
 * one, and the off-by-one is silent: term 1's price is returned for term 2,
 * which is the three-month term being charged at the four-month price.
 * {@see Domain/Calendar/Term} makes the base explicit in the type so the
 * conversion cannot be forgotten.
 *
 * THIS TABLE CAN ONLY EVER HOLD USD, AND THAT IS AN ACCIDENT.
 *
 * `fraisTables()` in `_rates_lib.php` lists five fee tables to resynchronise
 * when the rate moves, and this is one of them. But the resync begins with
 *
 *     SELECT COUNT(*) FROM information_schema.COLUMNS
 *      WHERE TABLE_NAME = :t AND COLUMN_NAME = 'fee_currency'
 *     ... if 0 continue;
 *
 * and no migration ever adds `fee_currency` to this table or to
 * `individual_fees`. So two of the five are silently skipped on every run: a
 * per-term price and a negotiated pupil price must be entered in dollars, while
 * a class price may be entered in francs. The port keeps the single `fee_usd`
 * column — adding a native amount here would be inventing schema — but
 * docs/PORT.md records it as a gap to close in the module, not in the database.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('class_term_fees', static function ($t) {
            $t->unsignedInteger('id')->autoIncrement()->primary();
            $t->string('class_level', 128);
            $t->string('payment_type', 128);
            // TINYINT UNSIGNED in the legacy, and NOT NULL with no default:
            // a row here is meaningless without a term.
            $t->unsignedTinyInteger('terme');
            $t->decimal('fee_usd', 15, 8)->default(0);
            $t->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $t->unique(['class_level', 'payment_type', 'terme'], 'uq_class_term_fees');
            $t->index(['payment_type'], 'idx_ctf_type');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('class_term_fees');
    }
};
