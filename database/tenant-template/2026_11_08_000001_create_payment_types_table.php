<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * The school's catalogue of fee types. "Minerval", "Uniforme", "Inscription"…
 *
 * NO `CREATE TABLE` EXISTS FOR THIS TABLE ANYWHERE IN THE LEGACY TREE. The
 * schema below is RECONSTRUCTED, and each column names the statement that
 * proves it:
 *
 *   id, label, is_default   `api/getPaymentTypes.php` SELECTs exactly these
 *                           three, and `api/savePaymentType.php` INSERTs
 *                           `(school_id, label, is_default)`.
 *   is_individual           `_bootstrap.php:150` —
 *                           `ADD COLUMN is_individual TINYINT(1) NOT NULL
 *                            DEFAULT 0 AFTER is_default`
 *   billing_cycle           `_bootstrap.php:158` —
 *                           `ADD COLUMN billing_cycle
 *                            ENUM('mensuel','unique','trimestriel') NOT NULL
 *                            DEFAULT 'mensuel' AFTER is_individual`
 *
 * So the column list and its ORDER are both attested; only the widths of
 * `label` and the exact integer type of `id` are inferred, from this module's
 * uniform use of `VARCHAR(128)` for a type label (`class_type_fees
 * .payment_type`, `payment_groups.payment_type`) and `INT UNSIGNED
 * AUTO_INCREMENT` for every key it does declare.
 *
 * THE DEFAULT IS 'mensuel', AND THAT IS NOT A GUESS — the legacy says why:
 * *"Defaults to 'mensuel' ON PURPOSE — that is what every existing fee has
 * always been treated as, so adding this column changes no balance anywhere."*
 * A fee charged once a year that is left on the default is billed ten times.
 * The migration cannot fix that; it can only refuse to make it worse, which is
 * why the default is kept rather than "corrected" to something safer-looking.
 *
 * ONE ADDED CONSTRAINT: `uq_payment_type_label`.
 *
 * `savePaymentType.php` inserts a label after checking in PHP that it does not
 * already exist — a check-then-act with no unique key behind it, so two
 * accountants adding "Transport" at the same moment both pass the check and
 * both insert. Two rows then share a label, and because EVERY fee lookup is
 * keyed on the LABEL (`class_type_fees.payment_type`, `individual_fees
 * .payment_type`, `payments.motife` are all the label as text, never this
 * table's id), the duplicate is not merely untidy: the two rows can carry
 * different periodicities for what the screen shows as one fee.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('payment_types', static function ($t) {
            $t->unsignedInteger('id')->autoIncrement()->primary();
            $t->string('label', 128);
            // The type pre-selected in the payment dialog. The legacy has no
            // constraint keeping exactly one row flagged, and neither does
            // this: `rendreFeeTypeListe()` takes the first it finds, so two
            // defaults are a presentation quirk rather than a wrong figure.
            $t->boolean('is_default')->default(false);
            // An "individual" type is excluded from the dashboard's collected
            // total (`$excluIndv` in accounter_dash.php) but INCLUDED in the
            // treasury's (`exp_treasury()`). That divergence is real and is
            // documented in docs/PORT.md; the column itself is just a flag.
            $t->boolean('is_individual')->default(false);
            $t->enum('billing_cycle', ['mensuel', 'unique', 'trimestriel'])
                ->default('mensuel');

            $t->unique(['label'], 'uq_payment_type_label');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('payment_types');
    }
};
