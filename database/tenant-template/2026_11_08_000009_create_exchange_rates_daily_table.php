<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * The exchange rate, one row per day. Set by the accountant when they open the
 * till.
 *
 * Transcribed from the legacy `CREATE TABLE IF NOT EXISTS
 * exchange_rates_daily` (`accounter/_rates_lib.php:66`, inside
 * `tauxAssurerSchema()`), minus `school_id` and with that column dropped from
 * the front of `uq_ecole_jour` — which leaves a unique key on `rate_date`
 * alone, renamed `uq_jour` because "école" no longer means anything in a
 * one-school database. Legacy columns: 12. Here: 11.
 *
 * WHAT THIS TABLE FIXED, in the legacy's own words: *"`exchange_rates` portait
 * UN taux par école, écrasé à chaque modification : personne ne pouvait dire à
 * quel taux la caisse avait travaillé mardi."* A dated rate is what lets a
 * receipt be reprinted with the figure that was handed over.
 *
 * THE MIRROR TABLE IS NOT PORTED. The legacy keeps the old single-row
 * `exchange_rates` alive and writes to it as well, because *"douze endroits la
 * lisent"* and rewriting all twelve at once would have turned a rate change
 * into an accounting refactor. That reasoning is about migrating a live system,
 * not about the design: here there is one reader — {@see
 * Infrastructure/Persistence/DailyRateRepository} — so there is nothing to
 * mirror for. A row in `exchange_rates` would be a second source of truth
 * whose only job is to disagree with this one eventually.
 *
 * THE DAY IS THE DATABASE'S DAY, NOT PHP'S, and that is not fussiness. The
 * legacy says why: *"Les deux horloges ne sont pas sur le même fuseau dans
 * cette installation, et toutes les autres dates du module se comparent en SQL
 * ; un taux daté côté PHP aurait changé de jour trois heures avant le reste de
 * l'application."* `tauxDateDuJour()` therefore asks `SELECT CURDATE()`. This
 * port injects a `ClockPort` instead — the same decision made explicit and
 * testable — and the repository compares dates as strings, never with a
 * driver-specific date function.
 *
 * READING IT FALLS BACK, IN ORDER: today's row; else the most recent row
 * BEFORE today — *"un jour sans saisie travaille au taux de la veille, ce qui
 * est ce que fait une caisse en vrai"*; else the module-wide defaults, CDF
 * 2800 and UGX 3700. `exact` tells the caller which of the three it got, so a
 * screen can say "the day's rate is set" rather than implying it.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('exchange_rates_daily', static function ($t) {
            $t->unsignedInteger('id')->autoIncrement()->primary();
            $t->date('rate_date');
            // Francs per dollar. DECIMAL(12,4) in the legacy — narrower than
            // the fee columns because a rate is a rate, not an amount, and
            // 2800.0000 needs no more.
            $t->decimal('rate_cdf', 12, 4)->default(2800.0);
            $t->decimal('rate_ugx', 12, 4)->default(3700.0);
            // saisi  : the accountant typed the rate
            // report : they carried yesterday's forward
            // marche : they accepted the market rate offered
            $t->enum('source', ['saisi', 'report', 'marche'])->default('saisi');
            // What open.er-api.com said that day, recorded alongside. NEVER
            // applied on its own — the legacy is firm about it and right:
            // "Un taux de marché n'est pas le taux auquel une école de
            // Lubumbashi change effectivement ses billets, et le faire entrer
            // en caisse sans arbitrage humain fausserait la journée."
            $t->decimal('market_cdf', 12, 4)->nullable();
            $t->decimal('market_ugx', 12, 4)->nullable();
            $t->string('set_by', 128)->nullable();
            $t->string('set_by_name', 255)->nullable();
            $t->dateTime('created_at')->useCurrent();
            $t->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $t->unique(['rate_date'], 'uq_jour');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('exchange_rates_daily');
    }
};
