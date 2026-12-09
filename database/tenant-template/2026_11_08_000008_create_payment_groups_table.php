<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * Ties the several `payments` rows of one multi-type transaction together.
 *
 * Transcribed from the legacy `CREATE TABLE IF NOT EXISTS payment_groups`
 * (`accounter/_bootstrap.php:281`), minus `school_id` and with that column
 * dropped from the front of `idx_pg_school` (which then becomes an index on
 * `group_id` alone). Legacy columns: 7. Here: 6.
 *
 * WHY IT IS A SIDE TABLE — the legacy's reason, and it is a good one:
 * *"Deliberately a side table rather than a column on `payments`: every
 * existing query against `payments` keeps working untouched, and a group is
 * purely additive metadata. One row per (group, payment). Dropping the table
 * degrades a grouped payment back into independent single-type payments — no
 * data is lost."*
 *
 * THE INSTALL-TIME COLLATION ALTER IS REPLACED BY A FOREIGN KEY.
 *
 * The legacy follows the CREATE with a block that reads `payments`'
 * `TABLE_COLLATION` out of `information_schema` and runs `ALTER TABLE
 * payment_groups CONVERT TO CHARACTER SET … COLLATE …` to match it, because —
 * its words — *"A table created under a different server default … makes any
 * SQL join between the two fail with 'Illegal mix of collations'."* That is a
 * real problem solved at the wrong moment: it runs on every request that loads
 * the bootstrap, and it only notices after a join has already failed somewhere.
 *
 * `fk_pg_payment` needs exactly the same agreement, so declaring it both states
 * the relationship and moves the collation check into the migration, where a
 * mismatch is a loud failure at deploy time rather than a puzzling one in
 * production. `uq_payment_id` on `payments` is what makes it declarable at all
 * — the legacy had no unique key for it to reference.
 *
 * `cascadeOnDelete` IS THE RIGHT FATE HERE, unlike the parent row. A group
 * membership describes a payment; with the payment gone it describes nothing.
 * Note that this only fires on a real DELETE — binning a payment sets
 * `record_state = 'trashed'` and leaves the row, so the group survives a trip
 * through the bin intact, which is what `restorePayment.php` needs.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('payment_groups', static function ($t) {
            $t->unsignedInteger('id')->autoIncrement()->primary();
            $t->string('group_id', 32);
            $t->string('payment_id', 20);
            // The type this row of the transaction covers. Denormalised from
            // payments.motife so the group can be summarised without touching
            // the ledger; '' on a row written before the column was populated.
            $t->string('payment_type', 128)->default('');
            // Display order within the transaction — the sequence the
            // accountant entered the types in, so a receipt lists them the way
            // it was filled in rather than alphabetically.
            $t->unsignedSmallInteger('seq')->default(0);
            $t->timestamp('created_at')->useCurrent();

            $t->unique(['group_id', 'payment_id'], 'uq_pg');
            $t->index(['group_id'], 'idx_pg_group');
            $t->index(['payment_id'], 'idx_pg_payment');

            $t->foreign('payment_id')->references('payment_id')->on('payments')
                ->cascadeOnDelete()->name('fk_pg_payment');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('payment_groups');
    }
};
