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
    });

    Capsule::table('s_multisites')->insert([
        ['active' => 1, 'key' => 'default', 'domain' => 'shop.example.com'],
        ['active' => 1, 'key' => 'kids', 'domain' => 'https://Kids.Example.org:8443/'],
        ['active' => 0, 'key' => 'old', 'domain' => 'old.example.net'],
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
