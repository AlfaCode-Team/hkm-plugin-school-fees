<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;

/**
 * A clock that does not move unless told to.
 *
 * SAFE HERE, AND NOT SAFE EVERYWHERE. This plugin only ever RECORDS instants
 * — `submitted_at`, `decided_at`, `trashed_at`, `returned_on` — and does no
 * arithmetic on them, so freezing the clock changes what is written and
 * nothing that is computed. `school.transport` deliberately refuses a
 * ClockPort for the opposite reason: its scan debounce measures an interval,
 * and a frozen clock there would agree with itself while production was three
 * hours out.
 *
 * What it buys is the period boundary. The legacy's `date('n') - 1` could only
 * ever be exercised in whatever month the test happened to run in, so the
 * 31 December / 1 January rollover — where a dépense lands in the wrong YEAR,
 * not merely the wrong month — was untestable.
 */
final class FrozenClock implements ClockPort
{
    private \DateTimeImmutable $at;

    public function __construct(string $at = '2026-11-08 10:00:00')
    {
        $this->at = new \DateTimeImmutable($at);
    }

    public function now(): \DateTimeImmutable
    {
        return $this->at;
    }

    public function timestamp(): int
    {
        return $this->at->getTimestamp();
    }

    public function set(string $at): void
    {
        $this->at = new \DateTimeImmutable($at);
    }

    public function advance(string $interval): void
    {
        $this->at = $this->at->modify($interval);
    }
}
