<?php

declare(strict_types=1);

/**
 * Published or in the workshop: the same bootstrap, so this suite can gate the
 * package in its own repository.
 */

$packageRoot = dirname(__DIR__);
$autoload = $packageRoot . '/vendor/autoload.php';

if (is_file($autoload)) {
    require $autoload;
} else {
    $workshop = dirname($packageRoot, 2);

    require $workshop . '/src/helpers.php';

    $prefixes = [
        'Wispr\\Admin\\' => $packageRoot . '/src/',
        'Wispr\\Database\\' => $workshop . '/packages/database/src/',
        'Wispr\\' => $workshop . '/src/',
    ];

    spl_autoload_register(static function (string $class) use ($prefixes): void {
        foreach ($prefixes as $prefix => $directory) {
            if (!str_starts_with($class, $prefix)) {
                continue;
            }

            $file = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($file)) {
                require_once $file;
            }

            return;
        }
    });
}
