<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * Boarding fees — their own catalogue, keyed by LABEL rather than by a row in
 * `payment_types`.
 *
 * Transcribed from the legacy `CREATE TABLE IF NOT EXISTS internat_fees`
 * (`accounter/_bootstrap.php:481`), minus `school_id` and with that column
 * dropped from the front of `uq_intf`, plus `billing_cycle` added at
 * `accounter/_bootstrap.php:481-486`. Legacy columns: 9 with the ALTER. Here: 8.
 *
 * WHY BOARDING FEES ARE NOT PAYMENT TYPES — the legacy's reason, kept because
 * it is also the reason this table is the resolver's LAST step:
 *
 *   *"Les frais d'internat forment leur propre catalogue : ils ne figurent pas
 *   dans payment_types, d'où PAYMENT_CYCLES est construit… La colonne vit sur
 *   leur table plutôt que d'ajouter une ligne factice dans payment_types, qui
 *   les ferait apparaître dans le sélecteur général alors qu'ils ne concernent
 *   que les internes."*
 *
 * So a boarding label finds nothing in `class_type_fees` and nothing in
 * `payment_types`, which is exactly why `obtenirFraisClasse()` ends with a
 * lookup here, and why `cycleFrais()` — which reads `PAYMENT_CYCLES`, built
 * from `payment_types` — would report 'mensuel' for a boarding fee configured
 * as 'unique'. The periodicity has to be read from THIS column for a boarding
 * label. {@see Domain/Fees/BillingCycleTable}.
 *
 * THE PRICE AND THE ENTITLEMENT ARE SEPARATE, DELIBERATELY. The legacy is
 * explicit: *"The price is per class; WHO may be charged it is gated separately
 * by estInterne()."* This table says what boarding costs for a class. Whether a
 * given pupil boards is `school.boarding`'s answer, and this module must ask
 * rather than assume — a day pupil resolved against a boarding label would
 * otherwise be billed for a bed.
 *
 * `class_level` DEFAULTS TO THE SENTINEL `'__global__'`, which is how one price
 * covers every class — and unlike the other fee tables, here the sentinel is
 * the DEFAULT rather than an exception, because most schools charge one
 * boarding rate.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('internat_fees', static function ($t) {
            $t->unsignedInteger('id')->autoIncrement()->primary();
            $t->string('label', 128)->default('Internat');
            $t->string('class_level', 128)->default('__global__');
            $t->decimal('fee_usd', 15, 8)->default(0);
            // This table DOES carry the native pair — it is in the original
            // CREATE rather than bolted on, which is why fraisResynchroniser()
            // finds `fee_currency` here and recomputes the mirror.
            $t->decimal('fee_amount', 18, 4)->default(0);
            $t->enum('fee_currency', ['USD', 'CDF', 'UGX'])->default('USD');
            $t->enum('billing_cycle', ['mensuel', 'unique', 'trimestriel'])
                ->default('mensuel');
            $t->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $t->unique(['label', 'class_level'], 'uq_intf');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('internat_fees');
    }
};
