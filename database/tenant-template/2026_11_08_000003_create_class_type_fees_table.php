<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * A price per class AND fee type. The table the fee resolver reaches for most.
 *
 * Transcribed from the legacy `CREATE TABLE IF NOT EXISTS class_type_fees`
 * (`accounter/_bootstrap.php:244`), minus its `school_id` column and with that
 * column dropped from the front of `uq_ctf` (renamed here to
 * `uq_class_type_fees`, because `class_term_fees` claimed `uq_ctf` too and
 * SQLite scopes index names per DATABASE), plus the two multi-currency
 * columns added at `_bootstrap.php:247` — the same ALTER that patches
 * `class_fees`, applied to both tables by one `foreach`.
 *
 * Legacy columns: 8 (id, school_id, class_level, payment_type, fee_usd,
 * updated_at, then fee_amount and fee_currency from the ALTER). Here: 7, one
 * fewer because one school is one database.
 *
 * `'__global__'` IS A REAL CLASS NAME IN THIS COLUMN. It is the sentinel the
 * resolver falls back to — a price that applies to every class that has no row
 * of its own. Nothing in the schema distinguishes it from a class actually
 * called `__global__`, and nothing needs to: it is reserved by convention and
 * the convention holds because the class register could not produce that name.
 * Stated here because a reader scanning this table will otherwise read the
 * sentinel row as corrupt data.
 *
 * THE ORDER INSIDE THE RESOLVER'S LOOP IS SURPRISING AND IS NOT THIS TABLE'S
 * FAULT, but it is worth recording next to the columns it reads. The browser
 * resolver tries, in this order: this class's native amount, this class's USD
 * mirror, `__global__`'s native amount, `__global__`'s USD mirror. So a
 * `__global__` row carrying a native CDF amount LOSES to a class row carrying
 * only a stale USD mirror. {@see Domain/Fees/FeeResolver} reproduces it.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('class_type_fees', static function ($t) {
            $t->unsignedInteger('id')->autoIncrement()->primary();
            $t->string('class_level', 128);
            $t->string('payment_type', 128);
            $t->decimal('fee_usd', 15, 8)->default(0);
            $t->decimal('fee_amount', 18, 4)->default(0);
            $t->enum('fee_currency', ['USD', 'CDF', 'UGX'])->default('USD');
            $t->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $t->unique(['class_level', 'payment_type'], 'uq_class_type_fees');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('class_type_fees');
    }
};
