<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * A price negotiated for ONE pupil. The first step of the fee resolver, and the
 * only one where zero means something.
 *
 * Transcribed from the legacy `CREATE TABLE IF NOT EXISTS individual_fees`
 * (`accounter/_bootstrap.php:492`), minus `school_id` and with that column
 * dropped from the front of `uq_indv`. Legacy columns: 9. Here: 8.
 *
 * `fee_usd = 0` IS AN EXEMPTION, NOT AN ABSENT PRICE.
 *
 * This is the single most dangerous rule in the module, because the natural way
 * to write the lookup destroys it. Both resolvers test for PRESENCE, and both
 * say why in almost the same words — `obtenirFraisClasse()`: *"A value of 0 is
 * MEANINGFUL: it means this student does not pay this fee at all (bourse /
 * sponsorship), which is why every lookup tests for presence rather than for a
 * positive number"*; `ohadaFrais()`: *"An individual amount wins even when it is
 * exactly 0 … falling through to the class price would bill a sponsored pupil
 * the full fee."*
 *
 * A `?: ` chain, a `> 0` guard, or `array_filter()` anywhere on this table bills
 * a sponsored child the full minerval. The amount reaches the domain as a
 * `?Usd` where `null` is "no row" and `Usd::zero()` is "exempt", so the two
 * cannot collapse into each other — see {@see Domain/Fees/FeeTable}.
 *
 * AND IT OVERRIDES EVERY TERM ALIKE. Both resolvers return the individual
 * amount BEFORE consulting `class_term_fees`, with the same justification: *"a
 * negotiated price is a price for the year, not for one trimester."* So there
 * is deliberately no `terme` column here, and adding one would change what a
 * sponsored pupil pays.
 *
 * THE THREE DENORMALISED COLUMNS ARE SNAPSHOTS, not joins waiting to happen.
 * `student_name`, `class_level` and `family_id` are copied from the register at
 * the moment the price was agreed. Keeping them means the exonerations screen
 * still names the pupil after they leave, and still says which class the price
 * was agreed for after a promotion — which is the question an auditor asks.
 * They are NOT read by the resolver: it keys on `student_id` and
 * `payment_type` only, so a stale `class_level` here cannot misprice anything.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('individual_fees', static function ($t) {
            $t->unsignedInteger('id')->autoIncrement()->primary();
            // students.student_uniqid — a VARCHAR identifier, not this
            // database's own key, because the register is another module's.
            $t->string('student_id', 64);
            $t->string('student_name', 255)->default('');
            $t->string('class_level', 128)->default('');
            $t->string('family_id', 64)->default('');
            $t->string('payment_type', 128);
            // No fee_amount/fee_currency pair: see the note in
            // 2026_11_08_000004_create_class_term_fees_table.php. A negotiated
            // price can only be entered in dollars, and fraisResynchroniser()
            // skips this table silently.
            $t->decimal('fee_usd', 15, 8)->default(0);
            $t->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $t->unique(['student_id', 'payment_type'], 'uq_indv');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('individual_fees');
    }
};
