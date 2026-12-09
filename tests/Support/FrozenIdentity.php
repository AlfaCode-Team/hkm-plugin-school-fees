<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;

/**
 * An Identity with the permissions a test wants.
 *
 * `Identity` is `final readonly` with a public constructor, so this is a
 * factory rather than a fake — the real class, built directly. A mock would let
 * a permission check pass that the real object would refuse, which is the one
 * thing these tests are checking.
 */
final class FrozenIdentity
{
    /** @param list<string> $permissions */
    public static function with(array $permissions, string $userId = 'STF-1'): Identity
    {
        return new Identity(
            userId: $userId,
            tenantId: 'school-1',
            roles: ['comptable'],
            permissions: $permissions,
            tokenType: 'session',
            username: 'comptable',
            email: 'comptable@example.test',
            fullName: 'Jeanne Comptable',
        );
    }

    public static function accountant(string $userId = 'STF-1'): Identity
    {
        return self::with(['fees:collect', 'fees:trash'], $userId);
    }

    public static function readOnly(): Identity
    {
        return self::with([]);
    }
}
