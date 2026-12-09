<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Support;

/**
 * Read-only access to the legacy Elimu tree, for claims that must be checked
 * against the source they cite. {@see LegacyFees} loads the legacy functions;
 * this reads the LINES a citation names. The helper is copied from school-access
 * and school-enrolment rather than shared, because the test support package is
 * not a dependency of this plugin.
 */
final class LegacyTree
{
    public const ROOT = '/Users/user/Documents/HKMCODE/PROJECTS/ElimuSystem';

    public static function available(): bool
    {
        return is_dir(self::ROOT . '/public');
    }

    /** @return list<string> the file's lines, 0-indexed */
    public static function lines(string $relative): array
    {
        $path = self::ROOT . '/public/' . ltrim($relative, '/');

        return is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }
}
