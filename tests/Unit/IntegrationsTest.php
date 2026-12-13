<?php

use Elcreator\aCloudflare\Integrations\ADataForSeo;
use Elcreator\aCloudflare\Integrations\AImage;
use Elcreator\aCloudflare\Integrations\Integration;
use Elcreator\aCloudflare\Integrations\Integrations;
use Elcreator\aCloudflare\Integrations\SCommerce;
use Elcreator\aCloudflare\Integrations\SSeo;
use Elcreator\aCloudflare\Purge\DocumentTree;
use Elcreator\aCloudflare\Purge\PurgeCollector;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

/** A class that exists, standing in for the other package's. */
const ACF_PRESENT = AcfTestCore::class;

/**
 * Build `$class` with a stand-in (or the real, absent) package class, register it and return the
 * collector it feeds.
 *
 * @param class-string<Integration> $class
 */
function acfIntegration(string $class, bool $installed, ?Integration &$integration = null): PurgeCollector
{
    $collector = new PurgeCollector();
    $integration = new $class($installed ? ACF_PRESENT : null, new DocumentTree(new UrlBuilder('https://example.com/')), $collector);
    $integration->register(Illuminate\Container\Container::getInstance()->make('events'));

    return $collector;
}

function acfTable(string $name): void
{
    Capsule::schema()->create($name, function (Blueprint $table) {
        $table->increments('id');
    });
}

function acfAllPrefixes(PurgeCollector $collector): array
{
    $prefixes = [];

    foreach ($collector->pending() as $request) {
        $prefixes = [...$prefixes, ...($request['prefixes'] ?? [])];
    }

    sort($prefixes);

    return $prefixes;
}

function acfAllUrls(PurgeCollector $collector): array
{
    $urls = [];

    foreach ($collector->pending() as $request) {
        $urls = [...$urls, ...($request['urls'] ?? [])];
    }

    sort($urls);

    return $urls;
}

beforeEach(function () {
    $this->app = acfReset();
    $this->events = $this->app->make('events');

    Capsule::table('site_content')->insert([
        ['id' => 1, 'parent' => 0, 'alias' => 'index', 'published' => 1, 'deleted' => 0],
        ['id' => 10, 'parent' => 0, 'alias' => 'shop', 'published' => 1, 'deleted' => 0],
        ['id' => 11, 'parent' => 10, 'alias' => 'toys', 'published' => 1, 'deleted' => 0],
    ]);
    AcfTestCore::$urls = [1 => 'https://example.com/', 10 => 'https://example.com/shop/', 11 => 'https://example.com/shop/toys/'];
});

afterEach(function () {
    foreach (['s_products', 's_redirects'] as $table) {
        Capsule::schema()->dropIfExists($table);
    }
});

it('detects nothing on a site without the other packages', function () {
    foreach (Integrations::all() as $integration) {
        expect($integration->available())->toBeFalse();
    }
});

it('sCommerce: a product save purges the product, its categories, their listings and the home page', function (string $event) {
    acfTable('s_products');
    $collector = acfIntegration(SCommerce::class, true, $integration);

    expect($integration->available())->toBeTrue();

    $this->events->dispatch($event, [[
        'product' => (object) ['id' => 77, 'link' => 'https://example.com/shop/toys/robot', 'categories' => [11]],
    ]]);

    // the categories by prefix: with every facet (/shop/toys/color=red/) and page (?page=2) of them
    expect(acfAllUrls($collector))->toBe(['https://example.com/', 'https://example.com/shop/toys/robot'])
        ->and(acfAllPrefixes($collector))->toBe(['https://example.com/shop/', 'https://example.com/shop/toys/'])
        ->and($collector->pending()[0]['reason'])->toBe('scommerce')
        ->and($collector->pending()[0]['document_id'])->toBeNull();
})->with([
    'evolution.sCommerceAfterProductSave',
    'sCommerceAfterProductContentSave',
    'evolution.sCommerceAfterProductDuplicate',
    'sCommerce.ProductStockChanged',
]);

it('sCommerce: reads a flat payload with category models', function () {
    acfTable('s_products');
    $collector = acfIntegration(SCommerce::class, true);

    $this->events->dispatch('sCommerce.ProductStockChanged', [['url' => '/shop/toys/robot', 'category' => [(object) ['id' => 11]]]]);

    expect(acfAllUrls($collector))->toContain('/shop/toys/robot')
        ->and(acfAllPrefixes($collector))->toBe(['https://example.com/shop/', 'https://example.com/shop/toys/']);
});

it('sCommerce: also purges the product\'s query variants when Evo caches per GET parameters', function () {
    AcfTestCore::$config['cache_type'] = 2;
    acfTable('s_products');
    $collector = acfIntegration(SCommerce::class, true);

    $this->events->dispatch('sCommerce.ProductStockChanged', [['url' => '/shop/toys/robot', 'category' => [11]]]);

    expect(acfAllPrefixes($collector))->toContain('/shop/toys/robot', 'https://example.com/shop/toys/');
});

it('sCommerce: purges the categories by their exact URLs when purge.prefixes is off', function () {
    config(['cms.settings.aCloudflare.purge' => ['prefixes' => false]]);
    acfTable('s_products');
    $collector = acfIntegration(SCommerce::class, true);

    $this->events->dispatch('sCommerce.ProductStockChanged', [['url' => '/shop/toys/robot', 'category' => [11]]]);

    expect(acfAllUrls($collector))->toContain('https://example.com/shop/toys/', 'https://example.com/shop/')
        ->and(acfAllPrefixes($collector))->toBe([]);
});

it('sCommerce: does nothing when not installed, or when its tables are missing', function (bool $class) {
    $collector = acfIntegration(SCommerce::class, $class, $integration);

    $this->events->dispatch('evolution.sCommerceAfterProductSave', [['product' => ['link' => '/robot', 'categories' => [11]]]]);

    expect($integration->available())->toBeFalse()
        ->and($collector->pending())->toBe([]);
})->with(['class missing' => false, 'table missing' => true]);

it('sSeo: sitemap, robots.txt and llms.txt after a (proposed) sitemap or settings event; a redirect purges old_url', function () {
    acfTable('s_redirects');
    $collector = acfIntegration(SSeo::class, true);

    $this->events->dispatch(SSeo::EVENT_SITEMAP, [[]]);

    expect($collector->pending()[0]['urls'])->toBe(SSeo::FILES)
        ->and($collector->pending()[0]['host'])->toBeNull();

    $collector->flush();
    $this->events->dispatch(SSeo::EVENT_SETTINGS, [['host' => 'shop.example.org']]);

    expect($collector->pending()[0]['host'])->toBe('shop.example.org');

    $collector->flush();
    // Eloquent passes the model itself.
    $this->events->dispatch('eloquent.created: ' . SSeo::REDIRECT_MODEL, [(object) ['old_url' => '/old-page', 'new_url' => '/new']]);

    expect($collector->pending()[0]['urls'])->toBe(['/old-page'])
        ->and($collector->pending()[0]['reason'])->toBe('sseo_redirect');
});

it('sSeo: does nothing when not installed', function () {
    $collector = acfIntegration(SSeo::class, false);

    $this->events->dispatch(SSeo::EVENT_SITEMAP, [[]]);
    $this->events->dispatch('eloquent.created: ' . SSeo::REDIRECT_MODEL, [(object) ['old_url' => '/old-page']]);

    expect($collector->pending())->toBe([]);
});

it('aDataForSeo: a (proposed) fix event purges the fixed document and URLs, and nothing without the package', function (bool $installed) {
    $collector = acfIntegration(ADataForSeo::class, $installed);

    $this->events->dispatch(ADataForSeo::EVENT, [['document_id' => 11, 'urls' => ['/shop/']]]);

    expect(acfAllUrls($collector))->toBe($installed ? ['/shop/', 'https://example.com/shop/toys/'] : []);

    if ($installed) {
        expect($collector->pending()[0]['document_id'])->toBe(11);
    }
})->with(['installed' => true, 'absent' => false]);

it('aIMage: a (proposed) files-written event purges the files, and nothing without the package', function (bool $installed) {
    $collector = acfIntegration(AImage::class, $installed);

    $this->events->dispatch(AImage::EVENT, [['files' => ['assets/images/a.webp', 'assets/images/b.webp']]]);

    expect(acfAllUrls($collector))->toBe($installed ? ['assets/images/a.webp', 'assets/images/b.webp'] : []);
})->with(['installed' => true, 'absent' => false]);

it('an unreadable payload purges nothing and answers nothing', function () {
    acfTable('s_products');
    $collector = acfIntegration(SCommerce::class, true);
    $product = new class {
        public function __get($name)
        {
            throw new RuntimeException('boom');
        }

        public function __isset($name)
        {
            throw new RuntimeException('boom');
        }
    };

    $answers = $this->events->dispatch('sCommerce.ProductStockChanged', [['product' => $product]]);

    expect(array_filter($answers, static fn ($v) => $v !== null))->toBe([])
        ->and($collector->pending())->toBe([]);
});
