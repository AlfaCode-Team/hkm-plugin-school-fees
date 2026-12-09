<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\ValueObjects;

/**
 * Who did it: a staff identifier and the name to print next to it.
 *
 * The legacy stored the pair on every write — `recorded_by` /
 * `recorded_by_name`, `trashed_by`, `set_by` / `set_by_name` — and keeping both
 * is right rather than redundant. The id is the link; the NAME is a snapshot,
 * so a receipt issued by an accountant who has since left still says who took
 * the money. Resolving the name from the id at read time would make
 * the audit trail depend on a row in another module that may no longer exist.
 *
 * THIS PLUGIN NEVER AUTHENTICATES ANYONE. `addPayment.php` gates every
 * payment on a five-character PIN compared in SQL:
 *
 *     if (... || strlen($password) !== 5) { ... 'Données invalides' }
 *     SELECT id, staff_id, full_name FROM staff
 *      WHERE pass = :pass AND staff_role = 'Comptable' AND school_id = :sid
 *
 * `staff.pass` is `VARCHAR(10)` holding the PIN in PLAINTEXT — the table also
 * has an unused `pass_hash` column — so there is no hashing, no
 * `hash_equals()`, no attempt limit, and the comparison runs in the database's
 * accent- and case-insensitive collation, which widens the keyspace it accepts
 * rather than narrowing it. That is not ported, and not because it is
 * inconvenient: reproducing it would put a plaintext credential comparison
 * inside a module whose job is bookkeeping.
 *
 * An Actor arrives already established, from `Identity` plus whatever
 * confirmation gesture the project requires on the route. Who may take money is
 * the project's decision; what the money does is this module's.
 */
final readonly class Actor
{
    public const MAX_ID = 128;
    public const MAX_NAME = 255;

    private function __construct(
        public string $id,
        public string $name,
    ) {}

    public static function of(string $id, string $name = ''): self
    {
        return new self(
            mb_substr(trim($id), 0, self::MAX_ID),
            mb_substr(trim($name), 0, self::MAX_NAME),
        );
    }

    /**
     * The actor a row records. Both halves may legitimately be empty — the
     * legacy's columns default to `''` and nullable, and rows exist from
     * before the names were captured.
     */
    public static function stored(?string $id, ?string $name): self
    {
        return new self(trim((string) $id), trim((string) $name));
    }

    /**
     * The Direction acting as an office rather than a person.
     *
     * `demandes_depenses.php` writes the literal `decided_by = 'DIRECTION'`
     * and puts the head teacher's name in `decided_by_name`, read from
     * `schools.admin_fullname` and defaulting to 'Direction'. The office is
     * what holds the power to approve, so the office is what is recorded; the
     * name says which person exercised it that day.
     */
    public static function direction(string $name = 'Direction'): self
    {
        return self::of('DIRECTION', $name !== '' ? $name : 'Direction');
    }

    public function isAnonymous(): bool
    {
        return $this->id === '' && $this->name === '';
    }

    /** The name if there is one, else the id — never an empty label. */
    public function label(): string
    {
        if ($this->name !== '') {
            return $this->name;
        }

        return $this->id !== '' ? $this->id : 'Inconnu';
    }
}
