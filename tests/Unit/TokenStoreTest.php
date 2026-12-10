<?php

use Elcreator\aCloudflare\Support\TokenStore;

beforeEach(function () {
    acfReset();
    $this->dir = acfTempDir();
    $this->web = $this->dir . '/public';
    $this->core = $this->web . '/core';
    mkdir($this->core . '/custom', 0777, true);
    $this->noEnv = static fn (string $name): ?string => null;
});

function acfStore(object $t, string $file = '', ?callable $env = null): TokenStore
{
    return new TokenStore($t->core . '/custom/.env', $file, $t->web, $t->core, $env ?? $t->noEnv);
}

it('has no token when nothing is configured', function () {
    $store = acfStore($this);

    expect($store->get())->toBeNull()
        ->and($store->source())->toBeNull()
        ->and($store->masked())->toBe('')
        ->and($store->fingerprint())->toBe('');
});

it('reads the token from the process environment first', function () {
    file_put_contents($this->dir . '/token', 'from-file-token-000000');
    $store = acfStore($this, $this->dir . '/token', static fn ($n) => $n === 'CLOUDFLARE_API_TOKEN' ? 'from-env-token-0000000' : null);

    expect($store->get())->toBe('from-env-token-0000000')->and($store->source())->toBe('env');
});

it('reads CLOUDFLARE_API_TOKEN straight from core/custom/.env', function () {
    file_put_contents($this->core . '/custom/.env', "APP_ENV=prod\nexport CLOUDFLARE_API_TOKEN=\"quoted-token-123456789\" # comment\n");

    expect(acfStore($this)->get())->toBe('quoted-token-123456789')
        ->and(acfStore($this)->source())->toBe('env');

    file_put_contents($this->core . '/custom/.env', "CLOUDFLARE_API_TOKEN=plain-token-123456789 # note\n");

    expect(acfStore($this)->get())->toBe('plain-token-123456789');
});

it('falls back to the configured token file', function () {
    file_put_contents($this->dir . '/token', "  file-token-1234567890\n");
    $store = acfStore($this, $this->dir . '/token');

    expect($store->get())->toBe('file-token-1234567890')->and($store->source())->toBe('file');
});

it('masks the token to its first and last four characters', function () {
    expect(TokenStore::mask('abcdefghijklmnopqrstuvwxyz0123456789ABCD'))->toBe('abcd********ABCD')
        ->and(TokenStore::mask('short'))->toBe('*****')
        ->and(TokenStore::mask(null))->toBe('');
});

it('fingerprints without revealing the token', function () {
    file_put_contents($this->dir . '/token', 'secret-token-abcdefghijkl');
    $fingerprint = acfStore($this, $this->dir . '/token')->fingerprint();

    expect(strlen($fingerprint))->toBe(12)
        ->and(str_contains('secret-token-abcdefghijkl', $fingerprint))->toBeFalse()
        ->and($fingerprint)->not->toBe(substr(hash('sha256', 'secret-token-abcdefghijkl'), 0, 12));
});

it('saves a token to the configured file outside the web root with mode 600', function () {
    $file = $this->dir . '/private/cf-token';
    $store = acfStore($this, $file);

    $store->save('  saved-token-1234567890  ');

    expect(file_get_contents($file))->toBe("saved-token-1234567890\n")
        ->and($store->get())->toBe('saved-token-1234567890')
        ->and(glob($this->dir . '/private/.acf-secret-*'))->toBe([]);

    if (PHP_OS_FAMILY !== 'Windows') {
        expect(fileperms($file) & 0777)->toBe(0600);
    }

    $store->forget();
    expect(is_file($file))->toBeFalse();
});

it('allows a token file inside core/custom', function () {
    $store = acfStore($this, $this->core . '/custom/aCloudflare/token');
    $store->save('core-token-1234567890');

    expect($store->get())->toBe('core-token-1234567890');
});

it('refuses to save without a configured file, inside the web root, or a malformed token', function () {
    expect(fn () => acfStore($this)->save('token-1234567890'))->toThrow(RuntimeException::class, 'No token file is configured')
        ->and(fn () => acfStore($this, $this->web . '/token.txt')->save('token-1234567890'))->toThrow(RuntimeException::class, 'outside the web root')
        ->and(fn () => acfStore($this, $this->dir . '/token')->save('has space'))->toThrow(RuntimeException::class, 'contains spaces')
        ->and(is_file($this->web . '/token.txt'))->toBeFalse();
});

it('refuses relative paths, parent segments and core/ outside core/custom', function () {
    expect(fn () => acfStore($this, 'token.txt')->save('token-1234567890'))->toThrow(RuntimeException::class, 'outside the web root')
        ->and(fn () => acfStore($this, $this->dir . '/x/../public/token')->save('token-1234567890'))->toThrow(RuntimeException::class, 'outside the web root')
        ->and(fn () => acfStore($this, $this->core . '/token')->save('token-1234567890'))->toThrow(RuntimeException::class, 'outside the web root')
        ->and(fn () => acfStore($this, $this->web . '/new/dir/token')->save('token-1234567890'))->toThrow(RuntimeException::class, 'outside the web root')
        ->and(is_dir($this->web . '/new'))->toBeFalse();
});
