<?php

/**
 * Borrowed-core autoloading for the Pest bootstrap.
 *
 * aCloudflare has no vendor directory of its own: the suite borrows an Evolution CMS core's
 * autoloader (Illuminate, Pest) from `EVO_CORE_PATH_TEST` (default `../evolution/core`) and loads
 * the package from source.
 */

$core = getenv('EVO_CORE_PATH_TEST') ?: dirname(__DIR__, 2) . '/evolution/core';
$core = rtrim(str_replace('\\', '/', $core), '/');

if (!is_file($core . '/vendor/autoload.php')) {
    fwrite(STDERR, "aCloudflare tests need an Evolution CMS core to borrow an autoloader from.\n"
        . "Looked in: {$core}\n"
        . "Set EVO_CORE_PATH_TEST to point at one.\n");
    exit(1);
}

define('ACLOUDFLARE_EVO_CORE', $core);

require $core . '/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'Elcreator\\aCloudflare\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_file($path)) {
        require $path;
    }
});

// composer.json "autoload.files"
require dirname(__DIR__) . '/src/early.php';
