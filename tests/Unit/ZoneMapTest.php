<?php

use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Stands in for sMultisite's main class: its presence is what the detection looks for. */
final class AcfFakeMultisite
{
}

const ACF_ZONE_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const ACF_ZONE_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const ACF_ZONE_C = 'cccccccccccccccccccccccccccccccc';

beforeEach(function () {
    acfReset();
    $this->file = acfTempDir() . '/custom/config/aCloudflare/zones.php';
});

afterEach(function () {
    Schema::dropIfExists('s_multisites');
});

function acfMultisiteTable(): void
{
    Schema::create('s_multisites', function (Blueprint $table) {
        $table->id();
        $table->tinyInteger('active')->default(0);
        $table->string('key')->unique();
        $table->string('domain', 255);
        $table->integer('resource')->default(0);
    });

    Capsule::table('s_multisites')->insert([
        ['active' => 1, 'key' => 'default', 'domain' => 'shop.example.com', 'resource' => 0],
        ['active' => 1, 'key' => 'kids', 'domain' => 'https://Kids.Example.org:8443/', 'resource' => 10],
        ['active' => 0, 'key' => 'old', 'domain' => 'old.example.net', 'resource' => 20],
    ]);
}

it('builds one entry per host of EVO_SITE_HOSTNAMES', function () {
    expect(ZoneMap::fromHostnames('example.com, www.example.com:8080,https://Other.org/path,,example.com'))->toBe([
        ['key' => 'example.com', 'hosts' => ['example.com']],
        ['key' => 'www.example.com', 'hosts' => ['www.example.com']],
        ['key' => 'other.org', 'hosts' => ['other.org']],
    ]);
});

it('reads sMultisite sites keyed by s_multisites.key, skipping inactive ones', function () {
    acfMultisiteTable();
    AcfTestCore::$config['check_sMultisite'] = true;

    expect(ZoneMap::multisiteSites(AcfFakeMultisite::class))->toBe([
        ['key' => 'default', 'hosts' => ['shop.example.com']],
        ['key' => 'kids', 'hosts' => ['kids.example.org']],
    ]);
});

it('ignores sMultisite when it is absent, switched off or has no table', function () {
    AcfTestCore::$config['check_sMultisite'] = true;
    expect(ZoneMap::multisiteSites('Nope\NoSuchClass'))->toBeNull()
        ->and(ZoneMap::multisiteSites(AcfFakeMultisite::class))->toBeNull();

    acfMultisiteTable();
    AcfTestCore::$config['check_sMultisite'] = false;
    expect(ZoneMap::multisiteSites(AcfFakeMultisite::class))->toBeNull();
});

it('maps zones per multisite key and resolves hosts and URLs to them', function () {
    acfMultisiteTable();
    AcfTestCore::$config['check_sMultisite'] = true;
    $map = new ZoneMap($this->file, ZoneMap::multisiteSites(AcfFakeMultisite::class));

    $map->save(['default' => ACF_ZONE_A, 'kids' => strtoupper(ACF_ZONE_B), 'bad' => 'not-a-zone']);

    $fresh = new ZoneMap($this->file, ZoneMap::multisiteSites(AcfFakeMultisite::class));

    expect($fresh->zoneForHost('shop.example.com'))->toBe(ACF_ZONE_A)
        ->and($fresh->zoneForHost('https://www.kids.example.org/page?x=1'))->toBe(ACF_ZONE_B)
        ->and($fresh->zoneForKey('kids'))->toBe(ACF_ZONE_B)
        ->and($fresh->zoneForHost('unknown.test'))->toBeNull()
        ->and($fresh->zoneIds())->toBe([ACF_ZONE_A, ACF_ZONE_B])
        ->and($fresh->entries())->toBe([
            ['key' => 'default', 'hosts' => ['shop.example.com'], 'zone_id' => ACF_ZONE_A],
            ['key' => 'kids', 'hosts' => ['kids.example.org'], 'zone_id' => ACF_ZONE_B],
        ]);
});

it('treats a single zone as the default for every host', function () {
    $map = new ZoneMap($this->file, ZoneMap::fromHostnames('example.com,www.example.com'));
    $map->save([], ACF_ZONE_C);

    $fresh = new ZoneMap($this->file, ZoneMap::fromHostnames('example.com,www.example.com'));

    expect($fresh->zoneForHost('example.com'))->toBe(ACF_ZONE_C)
        ->and($fresh->zoneForHost('anything.else'))->toBe(ACF_ZONE_C)
        ->and($fresh->zoneIds())->toBe([ACF_ZONE_C])
        ->and(array_column($fresh->entries(), 'zone_id'))->toBe([ACF_ZONE_C, ACF_ZONE_C]);
});

it('writes a plain PHP config file', function () {
    (new ZoneMap($this->file, []))->save(['example.com' => ACF_ZONE_A]);

    expect(require $this->file)->toBe(['default' => '', 'zones' => ['example.com' => ACF_ZONE_A]]);
});

it('has an empty map when the file is missing or broken', function () {
    expect((new ZoneMap($this->file, []))->zoneIds())->toBe([]);

    mkdir(dirname($this->file), 0777, true);
    file_put_contents($this->file, '<?php return "nonsense";');

    expect((new ZoneMap($this->file, []))->zoneForHost('example.com'))->toBeNull();
});

it('knows the root document of every active sMultisite site', function () {
    acfMultisiteTable();
    AcfTestCore::$config['check_sMultisite'] = true;

    expect(ZoneMap::multisiteRoots(AcfFakeMultisite::class))->toBe([0 => 'shop.example.com', 10 => 'kids.example.org'])
        ->and(ZoneMap::multisiteRoots('Nope\\NoSuchClass'))->toBeNull();
});

it('takes the default site\'s host from the site when its row holds a local one', function () {
    acfMultisiteTable();
    AcfTestCore::$config['check_sMultisite'] = true;
    AcfTestCore::$config['site_url'] = 'https://shop.example.com/';
    Capsule::table('s_multisites')->where('key', 'default')->update(['domain' => 'localhost']);

    expect(ZoneMap::multisiteSites(AcfFakeMultisite::class)[0])->toBe(['key' => 'default', 'hosts' => ['shop.example.com']]);
});

it('builds a document URL on the domain of the sMultisite site it belongs to', function () {
    Capsule::table('site_content')->insert([
        ['id' => 5, 'parent' => 0, 'alias' => 'about', 'type' => 'document', 'content' => ''],
        ['id' => 10, 'parent' => 0, 'alias' => 'kids', 'type' => 'reference', 'content' => 'https://kids.example.org'],
        ['id' => 11, 'parent' => 10, 'alias' => 'toys', 'type' => 'document', 'content' => ''],
        ['id' => 12, 'parent' => 11, 'alias' => 'sale', 'type' => 'document', 'content' => ''],
    ]);
    // In the manager sMultisite's OnMakeDocUrl already answers with the domain; on the front end
    // and without it makeUrl() gives a path.
    AcfTestCore::$urls = [5 => '/about.html', 11 => '/toys.html', 12 => 'http://kids.example.org/toys/sale.html'];
    $roots = static fn () => [0 => 'shop.example.com', 10 => 'kids.example.org'];
    $urls = new \Elcreator\aCloudflare\Purge\UrlBuilder('https://shop.example.com/', $roots);

    expect($urls->forDocument(11))->toBe('https://kids.example.org/toys.html')
        ->and($urls->forDocument(5))->toBe('https://shop.example.com/about.html')
        // The listener's scheme is `server_protocol` (http in a console): the site URL's wins.
        ->and($urls->forDocument(12))->toBe('https://kids.example.org/toys/sale.html')
        ->and($urls->siteHost(12))->toBe('kids.example.org')
        ->and((new \Elcreator\aCloudflare\Purge\UrlBuilder('https://shop.example.com/', static fn () => null))->forDocument(11))->toBe('https://shop.example.com/toys.html');
});
