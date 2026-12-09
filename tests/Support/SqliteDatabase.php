<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DriverAware;

/**
 * A real SQLite DatabasePort for the integration tests.
 *
 * THIS IS THE NINTH COPY in the Elimu lineage — frontdesk, inventory, boarding,
 * library, transport, curriculum, expenses, accounting-ohada, and now this one.
 * (`hkm-plugin-payment` carries a tenth, a 50-line relative with a narrower
 * surface, which is not this class and not part of this port.) Every one of them
 * carries a comment saying it is one copy too many, which by now is a comment
 * that has stopped doing any work. The honest statement: the extraction is
 * OWED, and has been flagged and not acted on six times. It is not paid here
 * either, because paying it means creating a shared test package and releasing
 * it across nine standalone repositories, which is a task in its own right
 * rather than a side effect of porting a plugin — but nine copies is past the
 * point where the next plugin should add a tenth.
 *
 * NOT A MOCK. It runs the repository's actual SQL against the actual migrated
 * schema, which is the only way to catch the things that matter here: a column
 * that does not exist, a NOT NULL with no default, an index that does not
 * cover the query, a transaction that does not hold its row lock.
 *
 * It advertises DriverAware, so RowLocking resolves the SQLite form of the row
 * lock and the tests exercise the portability branch rather than bypassing it.
 */
final class SqliteDatabase implements DatabasePort, DriverAware
{
    public function __construct(private readonly \PDO $pdo)
    {
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        // SQLite PARSES every FOREIGN KEY and then IGNORES it unless this is
        // on, PER CONNECTION. `fk_pg_payment` is load-bearing here: it is what
        // replaces the legacy's install-time collation ALTER on
        // `payment_groups`, and it is only declarable because `uq_payment_id`
        // now exists for it to reference. Without the pragma a test asserting
        // that a group membership cannot name a payment that does not exist
        // would pass while the database accepted it.
        $this->pdo->exec('PRAGMA foreign_keys = ON');
    }

    /**
     * Apply the plugin's real migrations, then connect to the result.
     *
     * A FILE, not ':memory:'. LetMigrate's SQLiteDriver takes a PATH and opens
     * its own connection, so an in-memory database would be migrated in one
     * connection and queried in another — the tests would run against an empty
     * schema and every assertion would fail for the wrong reason.
     */
    public static function migrated(string $migrationsDir): self
    {
        $path = tempnam(sys_get_temp_dir(), 'fees-') . '.sqlite';

        $reg = \AlfaCode\LetMigrate\DriverRegistry::fromDriverAndGrammar(
            'sqlite',
            new \AlfaCode\LetMigrate\Driver\SQLite\SQLiteDriver($path),
            new \AlfaCode\LetMigrate\Driver\SQLite\SQLiteGrammar(),
        );

        $schema = $reg->schemaBuilder();
        $files  = glob(rtrim($migrationsDir, '/') . '/*.php') ?: [];
        sort($files);

        foreach ($files as $file) {
            (require $file)->up($schema);
        }

        $pdo = new \PDO('sqlite:' . $path);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $self = new self($pdo);
        $self->path = $path;

        return $self;
    }

    private ?string $path = null;

    /** Remove the temp database file. Called from tearDown. */
    public function discard(): void
    {
        if ($this->path !== null && is_file($this->path)) {
            @unlink($this->path);
        }
    }

    public function driver(): string
    {
        return 'sqlite';
    }

    public function query(string $sql, array $params = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);

        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function queryOne(string $sql, array $params = []): ?array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function execute(string $sql, array $params = []): int
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);

        return $st->rowCount();
    }

    public function upsert(string $table, array $values, array $conflictColumns, ?array $updateColumns = null): int
    {
        $updateColumns ??= array_values(array_diff(array_keys($values), $conflictColumns));

        $cols   = implode(', ', array_map(static fn (string $c): string => "\"{$c}\"", array_keys($values)));
        $binds  = implode(', ', array_map(static fn (string $c): string => ':' . $c, array_keys($values)));
        $target = implode(', ', array_map(static fn (string $c): string => "\"{$c}\"", $conflictColumns));

        $sql = "INSERT INTO \"{$table}\" ({$cols}) VALUES ({$binds})";

        if ($updateColumns === []) {
            $sql .= " ON CONFLICT ({$target}) DO NOTHING";
        } else {
            $set = implode(', ', array_map(
                static fn (string $c): string => "\"{$c}\" = EXCLUDED.\"{$c}\"",
                $updateColumns,
            ));
            $sql .= " ON CONFLICT ({$target}) DO UPDATE SET {$set}";
        }

        return $this->execute($sql, $values);
    }

    public function lastInsertId(?string $sequence = null): string
    {
        return (string) $this->pdo->lastInsertId();
    }

    public function beginTransaction(): void { $this->pdo->beginTransaction(); }
    public function commit(): void           { $this->pdo->commit(); }
    public function rollback(): void         { $this->pdo->rollBack(); }
    public function inTransaction(): bool    { return $this->pdo->inTransaction(); }

    /** Test-only reach-through for arranging and asserting rows. */
    public function pdo(): \PDO
    {
        return $this->pdo;
    }
}
