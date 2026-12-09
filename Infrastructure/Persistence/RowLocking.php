<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DriverAware;

/**
 * The one piece of driver-specific SQL this plugin needs.
 *
 * NOT A SEVENTH `SqlDialect`, DELIBERATELY — and this is the SECOND plugin to
 * refuse one. Five sibling plugins carry a class of that name with `now()`,
 * `today()` and friends, and the duplication is real debt. This plugin needs
 * none of those: every instant it records comes from an injected `ClockPort`,
 * and it does no date arithmetic in SQL at all — the daily rate is looked up by
 * comparing DATE strings, precisely so `CURDATE()` never appears here. So there
 * is nothing to branch on but the row lock. Copying a five-method class to use
 * one method would make the debt look larger than it is and give the eventual
 * extraction one more near-duplicate to reconcile.
 *
 * `driver()` is NOT on DatabasePort; it is the optional `DriverAware`
 * capability, reached through an `instanceof` check and never assumed. An
 * adapter that does not advertise one gets the MySQL form, because that is
 * what this application deploys on — guessing SQLite for an unknown adapter
 * would change what runs against production.
 */
final readonly class RowLocking
{
    private function __construct(public string $driver) {}

    public static function for(DatabasePort $db): self
    {
        return new self($db instanceof DriverAware ? $db->driver() : 'mysql');
    }

    /**
     * Row-level write lock on a SELECT.
     *
     * This is the clause that stops two accountants from each slipping a
     * dépense under the same remaining balance, and two Direction members from
     * both approving the same dépense. On MySQL it also takes a gap lock over
     * the index range the WHERE covers.
     *
     * SQLITE RETURNS '' DELIBERATELY, not as an omission: it serialises
     * writers at the database level, so a transaction already gives the
     * guarantee `FOR UPDATE` buys elsewhere. Emitting the clause there is a
     * syntax error; emitting nothing on MySQL is a silent race.
     *
     * NOTE THAT THE LOCK IS NOT THE WHOLE ANSWER. Every conditional UPDATE in
     * this repository also carries the state it expects in its WHERE and
     * checks the affected row count, so a lost lock cannot produce a wrong
     * answer — only a conflict. The legacy had the opposite shape: its
     * approval UPDATE carried `AND approval_status = 'pending'` and then never
     * looked at the count, so two simultaneous decisions both reported
     * success and the second one's `decided_by` silently replaced the first's.
     */
    public function forUpdate(): string
    {
        return match ($this->driver) {
            'sqlite' => '',
            default  => ' FOR UPDATE',   // mysql, pgsql
        };
    }
}
