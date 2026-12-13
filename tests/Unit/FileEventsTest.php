<?php

use Elcreator\aCloudflare\Listeners\FileEvents;
use Elcreator\aCloudflare\Purge\PurgeCollector;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Zones\ZoneMap;

/** A site root with assets/files/{a.css, logo.png, docs/{guide.pdf, deep/notes.txt}}. */
function acfFileSite(): string
{
    $root = acfTempDir() . '/site';
    mkdir($root . '/assets/files/docs/deep', 0777, true);
    file_put_contents($root . '/assets/files/a.css', 'a');
    file_put_contents($root . '/assets/files/logo.png', 'p');
    file_put_contents($root . '/assets/files/docs/guide.pdf', 'g');
    file_put_contents($root . '/assets/files/docs/deep/notes.txt', 'n');

    return str_replace('\\', '/', (string) realpath($root));
}

function acfFileRemoveTree(string $dir): void
{
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($dir);
}

function acfFileListener(string $root, string $siteUrl = 'https://example.com/', bool $configured = true, array $hosts = ['example.com', 'www.example.com']): PurgeCollector
{
    $zones = new ZoneMap(acfTempDir() . '/zones.php', [['key' => 'example.com', 'hosts' => $hosts]]);
    $zones->save([], $configured ? str_repeat('a', 32) : '');
    $collector = new PurgeCollector();
    (new FileEvents($zones, $collector, new UrlBuilder($siteUrl), $root))
        ->register(Illuminate\Container\Container::getInstance()->make('events'));

    return $collector;
}

function acfFileFire(string $event, array $params = []): array
{
    $name = str_contains($event, '.') ? $event : 'evolution.' . $event;

    return (array) Illuminate\Container\Container::getInstance()->make('events')->dispatch($name, [$params]);
}

/** @return list<string> sorted URLs of everything collected */
function acfFileUrls(PurgeCollector $collector): array
{
    $urls = [];

    foreach ($collector->pending() as $request) {
        array_push($urls, ...($request['urls'] ?? []));
    }

    $urls = array_values(array_unique($urls));
    sort($urls);

    return $urls;
}

/** @return list<string> the paths, each expected on both hosts */
function acfOnHosts(string ...$paths): array
{
    $urls = [];

    foreach ($paths as $path) {
        $urls[] = 'https://example.com' . $path;
        $urls[] = 'https://www.example.com' . $path;
    }

    sort($urls);

    return $urls;
}

beforeEach(function () {
    $this->app = acfReset();
    config(['cms.settings.aCloudflare.purge' => ['window' => 0]]);
    $this->root = acfFileSite();
});

it('purges an uploaded file on every host of the mapped zones, once for both upload events', function () {
    $collector = acfFileListener($this->root);
    $params = ['filepath' => $this->root . '/assets/files', 'filename' => 'logo.png'];

    acfFileFire('OnFileBrowserUpload', $params);
    acfFileFire('OnFileManagerUpload', $params);

    expect(acfFileUrls($collector))->toBe(acfOnHosts('/assets/files/logo.png'))
        ->and(array_column($collector->pending(), 'reason'))->toBe([FileEvents::REASON]);
});

it('purges a saved file and a new one', function () {
    $collector = acfFileListener($this->root);

    acfFileFire('OnFileBrowserSave', ['filepath' => $this->root . '/assets/files', 'filename' => 'a.css']);
    acfFileFire('OnFileBrowserNewFile', ['element' => 'file', 'filepath' => $this->root . '/assets/files', 'filename' => 'new.js']);

    expect(acfFileUrls($collector))->toBe(acfOnHosts('/assets/files/a.css', '/assets/files/new.js'));
});

it('purges both names of a renamed file, the new one for the 404 Cloudflare may hold', function () {
    $collector = acfFileListener($this->root);

    acfFileFire('OnFileBrowserRename', ['element' => 'file', 'filepath' => $this->root . '/assets/files', 'filename' => 'a.css', 'newname' => 'b.css']);

    expect(acfFileUrls($collector))->toBe(acfOnHosts('/assets/files/a.css', '/assets/files/b.css'));
});

it('purges every file of a deleted folder, listed before it went', function () {
    $collector = acfFileListener($this->root);
    $params = ['element' => 'dir', 'filepath' => $this->root . '/assets/files/docs'];

    acfFileFire('OnBeforeFileBrowserDelete', $params);
    expect($collector->pending())->toBe([]);
    acfFileRemoveTree($this->root . '/assets/files/docs');
    acfFileFire('OnFileBrowserDelete', $params);

    expect(acfFileUrls($collector))->toBe(acfOnHosts('/assets/files/docs/deep/notes.txt', '/assets/files/docs/guide.pdf'));
});

it('purges a deleted file and a deleted link by their names', function () {
    $collector = acfFileListener($this->root);

    acfFileFire('OnFileBrowserDelete', ['element' => 'file', 'filename' => 'a.css', 'filepath' => $this->root . '/assets/files']);
    acfFileFire('OnFileBrowserDelete', ['element' => 'link', 'filename' => 'shared', 'filepath' => $this->root . '/assets/files']);

    expect(acfFileUrls($collector))->toBe(acfOnHosts('/assets/files/a.css', '/assets/files/shared'));
});

it('takes the folder the before-event listed when an older core names it false afterwards', function () {
    $collector = acfFileListener($this->root);

    acfFileFire('OnBeforeFileBrowserDelete', ['element' => 'dir', 'filepath' => $this->root . '/assets/files/docs']);
    acfFileRemoveTree($this->root . '/assets/files/docs');
    acfFileFire('OnFileBrowserDelete', ['element' => 'dir', 'filepath' => false]);

    expect(acfFileUrls($collector))->toBe(acfOnHosts('/assets/files/docs/deep/notes.txt', '/assets/files/docs/guide.pdf'))
        ->and(array_filter($collector->pending(), static fn ($r) => !empty($r['everything'])))->toBe([]);
});

it('purges nothing it never listed, rather than everything', function () {
    $collector = acfFileListener($this->root);

    acfFileFire('OnFileBrowserDelete', ['element' => 'dir', 'filepath' => $this->root . '/assets/files/gone']);
    acfFileFire('OnFileBrowserRename', ['element' => 'dir', 'filepath' => false, 'newname' => 'other']);

    expect($collector->pending())->toBe([]);
});

it('maps paths under a symlinked site root, as configured or as resolved', function () {
    $link = dirname($this->root) . '/current';
    if (!@symlink($this->root, $link)) {
        $this->markTestSkipped('symlinks cannot be created here');
    }
    $zones = new ZoneMap(acfTempDir() . '/zones.php', [['key' => 'example.com', 'hosts' => ['example.com']]]);
    $zones->save([], str_repeat('a', 32));
    $collector = new PurgeCollector();
    (new FileEvents($zones, $collector, new UrlBuilder('https://example.com/'), $link . '/'))
        ->register(Illuminate\Container\Container::getInstance()->make('events'));

    acfFileFire('OnFileBrowserSave', ['filepath' => $link . '/assets/files', 'filename' => 'a.css']);
    acfFileFire('OnFileBrowserSave', ['filepath' => $this->root . '/assets/files', 'filename' => 'logo.png']);

    expect(acfFileUrls($collector))->toBe(['https://example.com/assets/files/a.css', 'https://example.com/assets/files/logo.png']);
});

it('purges the files of a renamed folder under both names', function () {
    $collector = acfFileListener($this->root);
    $params = ['element' => 'dir', 'filepath' => $this->root . '/assets/files/docs', 'newname' => 'manuals'];

    acfFileFire('OnBeforeFileBrowserRename', $params);
    rename($this->root . '/assets/files/docs', $this->root . '/assets/files/manuals');
    acfFileFire('OnFileBrowserRename', $params);

    expect(acfFileUrls($collector))->toBe(acfOnHosts(
        '/assets/files/docs/deep/notes.txt', '/assets/files/docs/guide.pdf',
        '/assets/files/manuals/deep/notes.txt', '/assets/files/manuals/guide.pdf',
    ));
});

it('purges a moved file where it was and where it is', function () {
    $collector = acfFileListener($this->root);
    $params = ['oldpath' => $this->root . '/assets/files/a.css', 'filename' => 'a.css', 'newpath' => $this->root . '/assets/files/docs'];

    acfFileFire('OnBeforeFileBrowserMove', $params);
    rename($this->root . '/assets/files/a.css', $this->root . '/assets/files/docs/a.css');
    acfFileFire('OnFileBrowserMove', $params);

    expect(acfFileUrls($collector))->toBe(acfOnHosts('/assets/files/a.css', '/assets/files/docs/a.css'));
});

it('purges only the copy of a copied file or folder', function () {
    $collector = acfFileListener($this->root);
    mkdir($this->root . '/assets/files/docs-copy/deep', 0777, true);
    file_put_contents($this->root . '/assets/files/docs-copy/guide.pdf', 'g');
    file_put_contents($this->root . '/assets/files/docs-copy/deep/notes.txt', 'n');

    acfFileFire('OnFileBrowserCopy', ['oldpath' => $this->root . '/assets/files/a.css', 'filename' => 'a-copy.css', 'newpath' => $this->root . '/assets/files']);
    acfFileFire('OnFileBrowserCopy', ['element' => 'dir', 'oldpath' => $this->root . '/assets/files/docs', 'filename' => 'docs-copy', 'newpath' => $this->root . '/assets/files']);

    expect(acfFileUrls($collector))->toBe(acfOnHosts(
        '/assets/files/a-copy.css', '/assets/files/docs-copy/deep/notes.txt', '/assets/files/docs-copy/guide.pdf',
    ));
});

it('purges every file an archive wrote', function () {
    $collector = acfFileListener($this->root);

    acfFileFire('OnFileBrowserUnzip', ['filepath' => $this->root . '/assets/files', 'filename' => 'bundle.zip',
        'files' => [$this->root . '/assets/files/a.css', $this->root . '/assets/files/css/main.css']]);

    expect(acfFileUrls($collector))->toBe(acfOnHosts('/assets/files/a.css', '/assets/files/css/main.css'));
});

it('purges what a plugin names through aCloudflare.FilesChanged, paths below the root or absolute, folders file by file', function () {
    $collector = acfFileListener($this->root);

    acfFileFire(FileEvents::CHANGED, ['paths' => ['assets/files/a.css', $this->root . '/assets/files/docs/deep']]);
    acfFileFire(FileEvents::CHANGED, ['path' => '/assets/files/logo.png']);

    expect(acfFileUrls($collector))->toBe(acfOnHosts('/assets/files/a.css', '/assets/files/docs/deep/notes.txt', '/assets/files/logo.png'));
});

it('encodes names, keeps a subfolder site prefix and skips files outside the site root', function () {
    $collector = acfFileListener($this->root, 'https://example.com/shop/');

    acfFileFire('OnFileBrowserUpload', ['filepath' => $this->root . '/assets/files', 'filename' => 'price list.pdf']);
    acfFileFire('OnFileBrowserUpload', ['filepath' => $this->root . '/assets/files', 'filename' => 'logo(1)+v2!.png']);
    acfFileFire('OnFileBrowserUpload', ['filepath' => $this->root . '/assets/files', 'filename' => 'файл#2.txt']);
    acfFileFire('OnFileBrowserUpload', ['filepath' => dirname($this->root), 'filename' => 'outside.txt']);

    // as a browser requests them (KCFinder names a second upload logo(1).png, sent unescaped), and
    // fully escaped where that differs
    expect(acfFileUrls($collector))->toBe(acfOnHosts(
        '/shop/assets/files/%D1%84%D0%B0%D0%B9%D0%BB%232.txt',
        '/shop/assets/files/logo%281%29%2Bv2%21.png',
        '/shop/assets/files/logo(1)+v2!.png',
        '/shop/assets/files/price%20list.pdf',
    ))->and(array_column(AcfTestCore::$events, 2))->toContain(
        '1 changed file(s) outside the site root have no URL to purge, e.g. ' . dirname($this->root) . '/outside.txt.'
    );
});

it('moves a loopback host onto purge.site_url, as document URLs are', function () {
    config(['cms.settings.aCloudflare.purge' => ['window' => 0, 'site_url' => 'https://example.com/']]);
    $collector = acfFileListener($this->root, 'http://localhost/', hosts: ['localhost']);

    acfFileFire('OnFileBrowserSave', ['filepath' => $this->root . '/assets/files', 'filename' => 'a.css']);

    expect(acfFileUrls($collector))->toBe(['https://example.com/assets/files/a.css']);
});

it('purges everything when more files changed than a purge sends', function () {
    config(['cms.settings.aCloudflare.purge' => ['window' => 0, 'batch_size' => 2, 'max_batches' => 1]]);
    $collector = acfFileListener($this->root);
    $params = ['element' => 'dir', 'filepath' => $this->root . '/assets/files'];

    acfFileFire('OnBeforeFileBrowserDelete', $params);
    acfFileFire('OnFileBrowserDelete', $params);

    expect(array_values(array_filter($collector->pending(), static fn ($r) => !empty($r['everything']))))
        ->toBe([['reason' => FileEvents::REASON, 'host' => null, 'everything' => true]])
        ->and(acfFileUrls($collector))->toBe([]);
});

it('never answers a before-event, which would refuse the change', function () {
    acfFileListener($this->root);

    foreach (['OnBeforeFileBrowserDelete', 'OnBeforeFileBrowserRename', 'OnBeforeFileBrowserMove'] as $event) {
        $answers = acfFileFire($event, ['element' => 'dir', 'filepath' => $this->root . '/assets/files/docs', 'oldpath' => $this->root . '/assets/files/docs']);

        expect(array_filter($answers, static fn ($answer) => $answer !== null))->toBe([]);
    }
});

it('purges nothing without a mapped zone, or with purge.files off', function () {
    $unmapped = acfFileListener($this->root, configured: false);
    acfFileFire('OnFileBrowserSave', ['filepath' => $this->root . '/assets/files', 'filename' => 'a.css']);
    expect($unmapped->pending())->toBe([]);

    $this->app = acfReset();
    config(['cms.settings.aCloudflare.purge' => ['window' => 0, 'files' => false]]);
    $off = acfFileListener($this->root);
    acfFileFire('OnFileBrowserSave', ['filepath' => $this->root . '/assets/files', 'filename' => 'a.css']);
    expect($off->pending())->toBe([]);
});
