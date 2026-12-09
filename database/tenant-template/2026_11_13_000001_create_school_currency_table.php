<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * THE SCHOOL'S BILLING CURRENCY — one row per school database.
 *
 * Legacy: `school_currency`, created at `public/accounter/_bootstrap.php:215`
 * with `school_id VARCHAR(255)` and `UNIQUE (school_id)`, and written by
 * `public/accounter/api/save_school_currency.php:28` as an upsert keyed on the
 * school. Under one school per database the school id is always the same value,
 * so it is not stored: the table holds exactly one row, enforced by `slot = 1`.
 *
 * WHAT THE CURRENCY MEANS HERE. Every stored amount is USD (`amount_usd`, the
 * canonical value; see docs/PORT.md §16). The currency a payment carries is how
 * it was RECEIVED and how its receipt is rendered. Changing this row therefore
 * never rewrites a stored amount. It changes two things: the default currency a
 * new payment is recorded in, and the rendering of an amount that is shown from
 * now on. Old receipts keep the currency they were printed in.
 */
return new class implements MigrationInterface
{
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('school_currency', function ($table): void {
            // Always 1. The unique key below and the domain's only write path
            // (`slot = 1`) are what make this a singleton.
            $table->unsignedTinyInteger('slot');

            // Validated against Domain\ValueObjects\Currency on the way in. A
            // CHECK constraint is not portable across the three drivers.
            $table->string('currency', 3);

            $table->string('updated_by', 255);
            $table->dateTime('updated_at');

            $table->unique(['slot'], 'uq_school_currency_slot');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('school_currency');
    }
};
