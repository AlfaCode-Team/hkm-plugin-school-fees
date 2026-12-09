<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\DatabaseDriverInterface;
use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * Create the `class_term_fees` unique that SQLite SKIPPED — for databases that
 * already ran the create migration and can never see its fix.
 *
 * THE BUG. `class_type_fees` declared a unique named `uq_ctf` on
 * (class_level, payment_type); `class_term_fees` declared a unique ALSO named
 * `uq_ctf`, on (class_level, payment_type, terme). In SQLite an index name is
 * unique per DATABASE, not per table, and
 * `SQLiteGrammar::compileIndexStatements()` emits
 * `CREATE UNIQUE INDEX IF NOT EXISTS` — so the second one was satisfied by the
 * first table's index and skipped, with the run reporting success.
 * `class_term_fees` therefore had NO unique constraint. Measured, in a school
 * database created by this plugin:
 *
 *     select name,tbl_name from sqlite_master where name='uq_ctf'
 *     → uq_ctf|class_type_fees           and nothing else
 *
 * WHY IT MATTERS HERE SPECIFICALLY. `FeeTable` keeps first-writer-wins when two
 * rows claim one (class, type, term) key, because the legacy system it ports
 * did and there is no better answer for existing data — and its docblock
 * argued that "a collision can only arrive in data that predates this port's
 * migrations", on the strength of this constraint. On SQLite that argument did
 * not hold: new duplicates could be written, and the screen and the ledger
 * could then pick different rows for the same class, neither pick stable
 * across two runs. The constraint is what makes the claim true.
 *
 * THE RENAME IN THE CREATE MIGRATION IS NOT ENOUGH. Both uniques are now named
 * for their table (`uq_class_type_fees`, `uq_class_term_fees`), which fixes
 * every database created from here on and none of the existing ones: a
 * migration recorded as applied is never read again. That is also why the
 * rename had to be paired with this file rather than done on its own.
 *
 * IT CHECKS FOR THE CONSTRAINT, NOT FOR A NAME, so on a database that already
 * got `uq_class_term_fees` from the create migration it adds nothing instead of
 * a second unique index on the same three columns.
 *
 * SQLITE ONLY. MySQL scopes index names per table, so nothing was skipped
 * there. PostgreSQL inlines UNIQUE into CREATE TABLE and refuses a duplicate
 * relation name, so the second migration failed loudly and there is nothing to
 * repair.
 *
 * IT CAN FAIL, AND THAT IS CORRECT: `CREATE UNIQUE INDEX` is refused if the
 * table already holds a duplicate key. A school that accumulated one has rows
 * a human has to choose between — `FeeTable::collisions()` reports exactly
 * which keys — and indexing over them silently is not an option.
 */
return new class implements MigrationInterface {
    private const TABLE = 'class_term_fees';

    private const NAME = 'uq_class_term_fees';

    /** @var list<string> */
    private const COLUMNS = ['class_level', 'payment_type', 'terme'];

    public function up(SchemaBuilderInterface $schema): void
    {
        $driver = $schema->getDriver();

        if ($driver->getPlatformName() !== 'sqlite' || !$schema->hasTable(self::TABLE)) {
            return;
        }

        if (self::covered($driver)) {
            return;
        }

        $schema->raw(sprintf(
            'CREATE UNIQUE INDEX IF NOT EXISTS %s ON %s (%s)',
            $driver->quoteIdentifier(self::NAME),
            $driver->quoteIdentifier(self::TABLE),
            implode(', ', array_map([$driver, 'quoteIdentifier'], self::COLUMNS)),
        ), []);
    }

    /**
     * Is a unique index already covering exactly these columns, in this order?
     *
     * `PRAGMA index_list` gives every index with its `unique` flag;
     * `PRAGMA index_info` gives one index's columns in order. `origin` is not
     * filtered, so a UNIQUE declared inline in CREATE TABLE counts as well as
     * a standalone CREATE UNIQUE INDEX — both enforce the constraint, and only
     * one of them has a name anybody chose.
     */
    private static function covered(DatabaseDriverInterface $driver): bool
    {
        foreach ($driver->fetchAll('PRAGMA index_list(' . $driver->quoteIdentifier(self::TABLE) . ')') as $index) {
            if ((int) ($index['unique'] ?? 0) !== 1) {
                continue;
            }

            $on = array_column(
                $driver->fetchAll('PRAGMA index_info(' . $driver->quoteIdentifier((string) $index['name']) . ')'),
                'name',
            );

            if ($on === self::COLUMNS) {
                return true;
            }
        }

        return false;
    }

    /**
     * No down(). Dropping it would restore a database to a state where a
     * uniqueness invariant the fee resolver's own docblock relies on is not
     * enforced. The create migration owns the index now; this only fills in
     * what SQLite skipped.
     */
    public function down(SchemaBuilderInterface $schema): void
    {
    }
};
