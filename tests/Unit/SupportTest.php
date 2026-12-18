<?php

use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;

beforeEach(function () {
    acfReset();
});

it('falls back to the English file when the translator only echoes keys', function () {
    expect(Lang::get('permission_use'))->toBe('Use aCloudflare')
        ->and(Lang::get('aCloudflare::global.job_unknown', ['job' => 'x']))->toBe('Unknown aCloudflare job "x".')
        ->and(Lang::get('no_such_key'))->toBe('aCloudflare::global.no_such_key');
});

it('keeps defaults for keys a site override left out', function () {
    config(['cms.settings.aCloudflare' => ['limits' => []]]);

    expect(Config::isEnabled())->toBeTrue()
        ->and(Config::queueDriver())->toBe('auto')
        ->and(Config::parallelism())->toBe(2)
        ->and(Config::staleAfter())->toBe(900)
        ->and(Config::mcpEnabled())->toBeTrue();
});

it('clamps limits to sane values', function () {
    config(['cms.settings.aCloudflare' => ['limits' => ['parallelism' => 0, 'stale_after' => 5]]]);

    expect(Config::parallelism())->toBe(1)
        ->and(Config::staleAfter())->toBe(60);
});

it('defines every English key once (PHP keeps the last of two silently)', function () {
    preg_match_all("/^\s*'([a-z0-9_]+)'\s*=>/m", file_get_contents(dirname(__DIR__, 2) . '/lang/en/global.php'), $m);

    expect(array_keys(array_filter(array_count_values($m[1]), static fn (int $n): bool => $n > 1)))->toBe([]);
});

it('ships only the English locale, with every key used by the code', function () {
    $root = dirname(__DIR__, 2);
    $english = require $root . '/lang/en/global.php';

    expect(array_map('basename', glob($root . '/lang/*', GLOB_ONLYDIR)))->toBe(['en']);

    $used = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));

    foreach ([...iterator_to_array($files), ...glob($root . '/views/*.php'), ...glob($root . '/database/migrations/*.php')] as $file) {
        $source = (string) file_get_contents((string) $file);
        preg_match_all("/aCloudflare::global\\.([a-z0-9_]+)/", $source, $full);
        preg_match_all("/Lang::get\\('([a-z0-9_]+)'/", $source, $short);
        // Views translate through a `$t('key')` closure over Lang::get.
        preg_match_all('/\$t\(\'([a-z0-9_]+)\'\s*[,)]/', $source, $view);
        $used = [...$used, ...$full[1], ...$short[1], ...$view[1]];
    }

    expect(array_values(array_diff(array_unique($used), array_keys($english))))->toBe([]);
});
