<?php

declare(strict_types=1);

/**
 * The Domain layer imports nothing outside Domain/, so the money arithmetic,
 * the state machines and the spending ceiling need no kernel, container or
 * database — only PSR-4 for this plugin's own namespace. A standalone plugin
 * repo has no vendor/ of its own, so the map is written out rather than read
 * from a composer autoloader.
 *
 * The kernel autoloader is still required, because the INTEGRATION suite needs
 * DatabasePort, TransactionManager, Identity, ClockPort and LetMigrate. The
 * unit suite never touches any of them.
 */
require __DIR__ . '/../../../../PHP/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'Plugins\\SchoolFees\\Tests\\' => __DIR__ . '/',
        'Plugins\\SchoolFees\\'        => dirname(__DIR__) . '/',
    ];

    foreach ($prefixes as $prefix => $base) {
        if (! str_starts_with($class, $prefix)) {
            continue;
        }
        $file = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
            return;
        }
    }
});
