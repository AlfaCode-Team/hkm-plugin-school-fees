<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\SchoolFees\Domain\ValueObjects\Currency;

/**
 * `school_currency`, the one row that names the school's billing currency.
 *
 * The write is `DatabasePort::upsert()` on `slot`, never a hand-written
 * `ON DUPLICATE KEY` (legacy, `save_school_currency.php:28`), so the same code
 * runs on MySQL, PostgreSQL and SQLite.
 */
final readonly class SchoolCurrencyRepository
{
    public function __construct(private DatabasePort $db) {}

    /** @throws RepositoryException */
    public function current(): ?Currency
    {
        try {
            $row = $this->db->queryOne('SELECT currency FROM school_currency WHERE slot = 1');
        } catch (\PDOException $e) {
            throw new RepositoryException(
                'Impossible de lire la devise de l’école.',
                layer: 'repository.school_currency',
                previous: $e,
            );
        }

        return $row === null ? null : Currency::stored((string) $row['currency']);
    }

    /** @throws RepositoryException */
    public function save(Currency $currency, string $by, string $at): void
    {
        try {
            $this->db->upsert(
                'school_currency',
                [
                    'slot'       => 1,
                    'currency'   => $currency->value,
                    'updated_by' => $by,
                    'updated_at' => $at,
                ],
                ['slot'],
                ['currency', 'updated_by', 'updated_at'],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException(
                'Impossible d’enregistrer la devise de l’école.',
                layer: 'repository.school_currency',
                previous: $e,
            );
        }
    }
}
