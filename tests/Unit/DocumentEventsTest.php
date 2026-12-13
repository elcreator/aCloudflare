<?php

use Elcreator\aCloudflare\aCloudflareServiceProvider;
use Elcreator\aCloudflare\Listeners\DocumentEvents;
use Elcreator\aCloudflare\Purge\DocumentTree;
use Elcreator\aCloudflare\Purge\PurgeCollector;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Database\Capsule\Manager as Capsule;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

const ACF_DOC_SITE = 'https://example.com/';

/**
 * The tree:  1 home, 2 news > 3 article > 4 child, 5 other, 6 draft (unpublished, under news).
 * `AcfTestCore::$urls` is the alias listing makeUrl() answers from.
 */
function acfDocSeed(): void
{
    Capsule::table('site_content')->insert([
        ['id' => 1, 'parent' => 0, 'alias' => 'index', 'published' => 1, 'deleted' => 0],
        ['id' => 2, 'parent' => 0, 'alias' => 'news', 'published' => 1, 'deleted' => 0],
        ['id' => 3, 'parent' => 2, 'alias' => 'article', 'published' => 1, 'deleted' => 0],
        ['id' => 4, 'parent' => 3, 'alias' => 'child', 'published' => 1, 'deleted' => 0],
        ['id' => 5, 'parent' => 0, 'alias' => 'other', 'published' => 1, 'deleted' => 0],
        ['id' => 6, 'parent' => 2, 'alias' => 'draft', 'published' => 0, 'deleted' => 0],
    ]);

    AcfTestCore::$urls = [
        1 => ACF_DOC_SITE,
        2 => ACF_DOC_SITE . 'news/',
        3 => ACF_DOC_SITE . 'news/article',
        4 => ACF_DOC_SITE . 'news/article/child',
        5 => ACF_DOC_SITE . 'other/',
        6 => ACF_DOC_SITE . 'news/draft',
    ];
}

function acfDocZones(bool $configured = true): ZoneMap
{
    $map = new ZoneMap(acfTempDir() . '/zones.php', [['key' => 'example.com', 'hosts' => ['example.com']]]);
    $map->save([], $configured ? str_repeat('a', 32) : '');

    return $map;
}

function acfDocListener(bool $configured = true): PurgeCollector
{
    $collector = new PurgeCollector();
    $listener = new DocumentEvents(new DocumentTree(new UrlBuilder(ACF_DOC_SITE)), acfDocZones($configured), $collector);
    $listener->register(Illuminate\Container\Container::getInstance()->make('events'));

    return $collector;
}

/** Dispatch as the core does: `evolution.<Name>` with the params wrapped in a list. */
function acfFire(string $event, array $params = []): array
{
    return (array) Illuminate\Container\Container::getInstance()->make('events')->dispatch('evolution.' . $event, [$params]);
}

/** @return list<string> sorted paths (relative to the site) of everything collected */
function acfPurged(PurgeCollector $collector): array
{
    $urls = [];

    foreach ($collector->pending() as $request) {
        foreach ($request['urls'] ?? [] as $url) {
            $urls[] = '/' . ltrim(substr($url, strlen(ACF_DOC_SITE)), '/');
        }
    }

    $urls = array_values(array_unique($urls));
    sort($urls);

    return $urls;
}

function acfEverything(PurgeCollector $collector): array
{
    return array_values(array_map(
        static fn ($r) => $r['reason'],
        array_filter($collector->pending(), static fn ($r) => !empty($r['everything']))
    ));
}

beforeEach(function () {
    $this->app = acfReset();
    config(['cms.settings.aCloudflare.purge' => ['window' => 0]]);
    acfDocSeed();
});

it('OnBeforeDocFormSave purges nothing', function () {
    $collector = acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 3]);

    expect($collector->pending())->toBe([])
        ->and(AcfTestCore::$deferred)->toBe([]);
});

it('OnDocFormSave purges the document, its ancestors, the home page and sitemap.xml', function () {
    $collector = acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 3]);
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 3]);

    expect(acfPurged($collector))->toBe(['/', '/news/', '/news/article', '/sitemap.xml'])
        ->and($collector->pending()[0]['reason'])->toBe('doc_save')
        ->and($collector->pending()[0]['document_id'])->toBe(3)
        ->and(AcfTestCore::$deferred)->toHaveCount(1);
});

it('purges the query variants of the page and its listings by prefix when Evo caches per GET parameters', function () {
    AcfTestCore::$config['cache_type'] = 2;
    $collector = acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 3]);
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 3]);

    $prefixes = [];
    foreach ($collector->pending() as $request) {
        foreach ($request['prefixes'] ?? [] as $url) {
            $prefixes[] = '/' . ltrim(substr($url, strlen(ACF_DOC_SITE)), '/');
        }
    }
    sort($prefixes);

    // the home page goes as its exact URL when sent (a root prefix would be everything)
    expect($prefixes)->toBe(['/', '/news/', '/news/article', '/sitemap.xml'])
        ->and(acfPurged($collector))->toBe(['/', '/news/', '/news/article', '/sitemap.xml']);
});

it('purges exact URLs only when Evo caches one copy per page, unless query_variants says otherwise', function () {
    AcfTestCore::$config['cache_type'] = 1;
    $collector = acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 3]);
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 3]);

    expect(array_filter(array_column($collector->pending(), 'prefixes')))->toBe([]);

    config(['cms.settings.aCloudflare.purge' => ['window' => 0, 'query_variants' => true]]);
    acfFire('OnDocPublished', ['docid' => 3]);

    expect(array_filter(array_column($collector->pending(), 'prefixes')))->not->toBe([]);
});

it('OnDocFormSave with a new alias purges the old URL and every old descendant URL', function () {
    $collector = acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 3]);
    Capsule::table('site_content')->where('id', 3)->update(['alias' => 'story']);
    // The listing is refreshed only after the event: makeUrl() still answers the old URLs here.
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 3]);

    expect(acfPurged($collector))->toBe(['/', '/news/', '/news/article', '/news/article/child', '/sitemap.xml']);
});

it('OnDocFormSave purges old and new URLs when the listing already knows the new one', function () {
    $collector = acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 3]);
    AcfTestCore::$urls[3] = ACF_DOC_SITE . 'news/story';
    AcfTestCore::$urls[4] = ACF_DOC_SITE . 'news/story/child';
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 3]);

    expect(acfPurged($collector))->toBe([
        '/', '/news/', '/news/article', '/news/article/child', '/news/story', '/news/story/child', '/sitemap.xml',
    ]);
});

it('OnDocFormSave after a parent change in the form purges the old and the new listings', function () {
    $collector = acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 3]);
    Capsule::table('site_content')->where('id', 3)->update(['parent' => 5]);
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 3]);

    expect(acfPurged($collector))->toBe(['/', '/news/', '/news/article', '/news/article/child', '/other/', '/sitemap.xml']);
});

it('OnDocFormSave compares published: a toggle in the form purges, hidden before and after does not', function () {
    $collector = acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 3]);
    Capsule::table('site_content')->where('id', 3)->update(['published' => 0]);
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 3]);

    expect(acfPurged($collector))->toContain('/news/article', '/news/');

    $collector->flush();
    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 6]);
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 6]);

    expect($collector->pending())->toBe([]);

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 6]);
    Capsule::table('site_content')->where('id', 6)->update(['published' => 1]);
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 6]);

    expect(acfPurged($collector))->toBe(['/', '/news/', '/news/draft', '/sitemap.xml']);
});

it('OnDocFormSave of a new document purges only when it is published', function () {
    $collector = acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'new', 'id' => '']);
    acfFire('OnDocFormSave', ['mode' => 'new', 'id' => 6]);

    expect($collector->pending())->toBe([]);

    Capsule::table('site_content')->insert(['id' => 7, 'parent' => 2, 'alias' => 'fresh', 'published' => 1, 'deleted' => 0]);
    AcfTestCore::$urls[7] = ACF_DOC_SITE . 'news/fresh';
    acfFire('OnDocFormSave', ['mode' => 'new', 'id' => 7]);

    expect(acfPurged($collector))->toBe(['/', '/news/', '/news/fresh', '/sitemap.xml']);
});

it('falls back to `user` as the id when DocumentEdit fires OnBeforeDocFormSave (core bug)', function () {
    $collector = acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'user' => 3]);
    Capsule::table('site_content')->where('id', 3)->update(['alias' => 'story']);
    AcfTestCore::$urls[3] = ACF_DOC_SITE . 'news/story';
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 3]);

    expect(acfPurged($collector))->toContain('/news/article', '/news/article/child', '/news/story');
});

it('escalates a URL change with more descendants than a purge could carry to Purge Everything', function () {
    config(['cms.settings.aCloudflare.purge' => ['window' => 0, 'batch_size' => 1, 'max_batches' => 2]]);
    $collector = acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 2]);
    Capsule::table('site_content')->where('id', 2)->update(['alias' => 'blog']);
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 2]);

    expect(acfEverything($collector))->toBe(['doc_save'])
        ->and(acfPurged($collector))->not->toContain('/news/article/child');
});

it('OnDocPublished and OnDocUnPublished purge the document, its ancestors, home and sitemap', function (string $event) {
    $collector = acfDocListener();

    acfFire($event, ['docid' => 3]);

    expect(acfPurged($collector))->toBe(['/', '/news/', '/news/article', '/sitemap.xml']);
})->with(['OnDocPublished', 'OnDocUnPublished']);

it('OnDocFormDelete and OnDocFormUnDelete purge the document, its children and its ancestors', function (string $event) {
    $collector = acfDocListener();

    acfFire($event, ['id' => 3, 'children' => [4]]);

    expect(acfPurged($collector))->toBe(['/news/', '/news/article', '/news/article/child', '/sitemap.xml'])
        ->and($collector->pending()[0]['reason'])->toBe('doc_delete');
})->with(['OnDocFormDelete', 'OnDocFormUnDelete']);

it('OnDocDuplicate purges the ancestors only when the copy is published', function () {
    $collector = acfDocListener();
    Capsule::table('site_content')->insert(['id' => 8, 'parent' => 3, 'alias' => 'copy', 'published' => 0, 'deleted' => 0]);

    acfFire('OnDocDuplicate', ['id' => 4, 'new_id' => 8]);

    expect($collector->pending())->toBe([]);

    Capsule::table('site_content')->where('id', 8)->update(['published' => 1]);
    acfFire('OnDocDuplicate', ['id' => 4, 'new_id' => 8]);

    expect(acfPurged($collector))->toBe(['/news/', '/news/article']);
});

it('a move purges old and new URLs of the subtree and both listings, captured before the move', function () {
    $collector = acfDocListener();

    $before = acfFire('onBeforeMoveDocument', ['id_document' => 3, 'old_parent' => 2, 'new_parent' => 5]);
    Capsule::table('site_content')->where('id', 3)->update(['parent' => 5]);
    AcfTestCore::$urls[3] = ACF_DOC_SITE . 'other/article';
    AcfTestCore::$urls[4] = ACF_DOC_SITE . 'other/article/child';
    // The core reports old_parent after reassigning it.
    $after = acfFire('onAfterMoveDocument', ['id_document' => 3, 'old_parent' => 5, 'new_parent' => 5]);

    expect(array_filter($before, static fn ($v) => $v !== null))->toBe([])
        ->and(array_filter($after, static fn ($v) => $v !== null))->toBe([])
        ->and(acfPurged($collector))->toBe([
            '/news/', '/news/article', '/news/article/child', '/other/', '/other/article', '/other/article/child',
        ])
        ->and($collector->pending()[0]['reason'])->toBe('doc_move');
});

it('OnSiteRefresh purges everything', function () {
    $collector = acfDocListener();

    acfFire('OnSiteRefresh');

    expect(acfEverything($collector))->toBe(['site_refresh']);
});

it('purges everything after a successful artisan cache:clear-full, and after no other command', function () {
    $collector = acfDocListener();
    $events = $this->app->make('events');

    $events->dispatch(new CommandFinished('cache:clear', new ArrayInput([]), new NullOutput(), 0));
    $events->dispatch(new CommandFinished('cache:clear-full', new ArrayInput([]), new NullOutput(), 1));

    expect($collector->pending())->toBe([]);

    $events->dispatch(new CommandFinished('cache:clear-full', new ArrayInput([]), new NullOutput(), 0));

    expect(acfEverything($collector))->toBe(['cache_clear']);
});

it('purges everything on a layout element save by default', function (string $event) {
    $collector = acfDocListener();

    acfFire($event, ['mode' => 'upd', 'id' => 9]);

    expect(acfEverything($collector))->toBe(['layout_change']);
})->with(DocumentEvents::LAYOUT_EVENTS);

it('records a layout change for the manager when layout_change is ask, and ignores it when off', function () {
    config(['cms.settings.aCloudflare.purge' => ['window' => 0, 'layout_change' => 'ask']]);
    $collector = acfDocListener();

    acfFire('OnChunkFormSave', ['mode' => 'upd', 'id' => 9]);

    expect($collector->pending())->toBe([])
        ->and(State::get(DocumentEvents::STATE_LAYOUT_PENDING))->toHaveCount(1)
        ->and(State::get(DocumentEvents::STATE_LAYOUT_PENDING)[0]['event'])->toBe('OnChunkFormSave')
        ->and(State::get(DocumentEvents::STATE_LAYOUT_PENDING)[0]['id'])->toBe(9);

    config(['cms.settings.aCloudflare.purge' => ['window' => 0, 'layout_change' => 'off']]);
    acfFire('OnTempFormSave', ['mode' => 'upd', 'id' => 3]);

    expect($collector->pending())->toBe([])
        ->and(State::get(DocumentEvents::STATE_LAYOUT_PENDING))->toHaveCount(1);
});

it('is not triggered by OnCacheUpdate or OnEmptyTrash', function () {
    $collector = acfDocListener();

    acfFire('OnCacheUpdate');
    acfFire('OnEmptyTrash', ['ids' => [3, 4]]);

    expect($collector->pending())->toBe([])
        ->and(AcfTestCore::$deferred)->toBe([]);
});

it('stays quiet on a site without a zone mapped', function () {
    $collector = acfDocListener(false);

    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 3]);
    acfFire('OnSiteRefresh');

    expect($collector->pending())->toBe([])
        ->and(AcfTestCore::$events)->toBe([]);
});

it('answers nothing to the core and collects nothing when the tree cannot be read', function () {
    Capsule::schema()->rename('site_content', 'site_content_away');

    try {
        $collector = new PurgeCollector();
        $listener = new DocumentEvents(new DocumentTree(new UrlBuilder(ACF_DOC_SITE)), acfDocZones(), $collector);
        $listener->register($this->app->make('events'));

        $answers = acfFire('onBeforeMoveDocument', ['id_document' => 3, 'old_parent' => 2, 'new_parent' => 5]);
        acfFire('onAfterMoveDocument', ['id_document' => 3, 'old_parent' => 5, 'new_parent' => 5]);
    } finally {
        Capsule::schema()->rename('site_content_away', 'site_content');
    }

    expect(array_filter($answers, static fn ($v) => $v !== null))->toBe([])
        ->and($collector->pending())->toBe([]);
});

it('is registered by the provider on boot', function () {
    $provider = new aCloudflareServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    $events = $this->app->make('events');

    expect($events->hasListeners('evolution.OnDocFormSave'))->toBeTrue()
        ->and($events->hasListeners('evolution.onBeforeMoveDocument'))->toBeTrue()
        ->and($events->hasListeners(DocumentEvents::COMMAND_FINISHED))->toBeTrue()
        ->and($events->hasListeners('evolution.OnCacheUpdate'))->toBeFalse()
        ->and($events->hasListeners('evolution.OnEmptyTrash'))->toBeFalse();
});

it('in a console process holds the purge of a save until the CMS has cleared its page cache', function () {
    $this->app->console = true;
    $collector = acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 3]);
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 3]);
    $held = acfPurged($collector);

    acfFire('OnCacheCleared', ['types' => [3], 'all_pages' => false, 'ids' => [3]]);

    expect($held)->toBe(['/', '/news/', '/news/article', '/sitemap.xml'])
        ->and(AcfTestCore::$deferred)->toBe([])
        ->and($collector->pending())->toBe([]);
});

it('in a console process sends a held purge when the command ends, on a core without OnCacheCleared', function () {
    $this->app->console = true;
    $collector = acfDocListener();

    acfFire('OnDocPublished', ['docid' => 5]);
    $held = $collector->pending();
    $this->app->make('events')->dispatch(new CommandFinished('evo:import', new ArrayInput([]), new NullOutput(), 0));

    expect($held)->not->toBe([])
        ->and($collector->pending())->toBe([]);
});

it('queues a rule re-sync when a page appears or goes and the live rule lists the cached pages', function () {
    State::put(\Elcreator\aCloudflare\Rules\RuleSync::STATE, ['zones' => [str_repeat('a', 32) => ['active' => true, 'mode' => 'allow']]]);
    acfDocListener();

    acfFire('OnBeforeDocFormSave', ['mode' => 'upd', 'id' => 3]);
    acfFire('OnDocFormSave', ['mode' => 'upd', 'id' => 3]);
    $edited = Capsule::table('system_cli_tasks')->count();

    acfFire('OnDocUnPublished', ['docid' => 5]);

    expect($edited)->toBe(0)
        ->and(Capsule::table('system_cli_tasks')->count())->toBe(1);
});
