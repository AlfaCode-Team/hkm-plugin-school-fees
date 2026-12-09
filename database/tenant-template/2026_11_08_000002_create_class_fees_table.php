<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * One price per class, for no particular fee type — the generic class fee.
 *
 * NO `CREATE TABLE` EXISTS FOR THIS TABLE EITHER. Reconstructed, with the
 * attestation for each column:
 *
 *   class_level, fee_usd        `api/saveClassFee.php:312` —
 *                               `INSERT INTO class_fees (school_id,
 *                                class_level, fee_usd)`
 *   fee_amount, fee_currency    `_bootstrap.php:247` —
 *                               `ADD COLUMN fee_amount DECIMAL(18,4) NOT NULL
 *                                DEFAULT 0 AFTER fee_usd, ADD COLUMN
 *                                fee_currency ENUM('USD','CDF','UGX') NOT NULL
 *                                DEFAULT 'USD' AFTER fee_amount`
 *   fee_usd's WIDTH             `_bootstrap.php:259` states it outright —
 *                               `ALTER TABLE class_fees MODIFY fee_usd
 *                                DECIMAL(15,8) NOT NULL DEFAULT 0`, with the
 *                               reason: *"class_fees.fee_usd was DECIMAL(10,2)
 *                                — widen so USD derived from a CDF/UGX amount
 *                                keeps precision"*.
 *
 * THE TWO AMOUNT COLUMNS ARE NOT REDUNDANT, AND WHICH IS AUTHORITATIVE DEPENDS
 * ON WHO IS READING.
 *
 * `fee_amount` + `fee_currency` are what the accountant typed — 40 000 CDF.
 * `fee_usd` is a DERIVED mirror, recomputed by `fraisResynchroniser()` in
 * `_rates_lib.php` every time the daily rate is set:
 *
 *     UPDATE `class_fees` SET fee_usd = fee_amount / :taux
 *      WHERE fee_currency = :dev AND fee_amount > 0
 *
 * and the legacy's reasoning for the mirror is sound — twenty screens read
 * `fee_usd`, so recomputing it in one place fixes all twenty at once.
 *
 * The catch, which this port has to resolve rather than inherit: the mirror is
 * only correct until the next rate move, and it is refreshed only when a
 * HUMAN opens the day's till and sets a rate. The browser-side resolver
 * (`obtenirFraisClasse()` in `accounter_dash.php`) reads the NATIVE amount and
 * divides by today's rate; the PHP-side resolver (`ohadaFrais()` in
 * `_ohada.php`) reads `fee_usd` and nothing else. On any day the rate was not
 * set, the screen and the ledger quote different prices for the same fee — and
 * both files carry a docblock swearing they must agree. See docs/PORT.md.
 *
 * `fee_amount = 0` IS NOT AN EXEMPTION HERE. The resolver tests `> 0` at the
 * class level, so a class price of zero means "not configured" and falls
 * through to `__global__`. Only `individual_fees` treats 0 as "this pupil pays
 * nothing", and only because that lookup tests PRESENCE. The asymmetry is
 * load-bearing in both directions and is preserved exactly.
 *
 * ONE ADDED CONSTRAINT: `uq_class_fee` on `class_level`.
 *
 * The legacy has no unique key and compensates in PHP: `saveClassFee.php` calls
 * `classeEnConflit()` to look for a differently-spelled row that the database's
 * accent-insensitive collation would consider the same name, then
 * `cfAlignerOrthographe()` to rewrite it. That is a check-then-act, and the
 * failure it guards against is not hypothetical — `_diag_frais.php` exists
 * solely to diagnose it, and its own summary is that *"deux classes se
 * partagent une seule ligne de tarif, et enregistrer la seconde écrase la
 * première"*. A unique key makes the second write fail loudly instead.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('class_fees', static function ($t) {
            $t->unsignedInteger('id')->autoIncrement()->primary();
            $t->string('class_level', 128);
            $t->decimal('fee_usd', 15, 8)->default(0);
            $t->decimal('fee_amount', 18, 4)->default(0);
            $t->enum('fee_currency', ['USD', 'CDF', 'UGX'])->default('USD');
            $t->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $t->unique(['class_level'], 'uq_class_fee');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('class_fees');
    }
};
