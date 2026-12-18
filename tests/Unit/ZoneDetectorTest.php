<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Zones\ZoneDetector;
use Elcreator\aCloudflare\Zones\ZoneMap;

const ACF_ZD_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const ACF_ZD_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

beforeEach(function () {
    acfReset();
    $this->file = acfTempDir() . '/zones.php';
    $this->map = fn (string $hosts) => new ZoneMap($this->file, ZoneMap::fromHostnames($hosts));
});

it('maps sites to the zone of their own or a parent domain, the closest one', function () {
    $zones = ($this->map)('example.com, shop.example.com, deep.eu.example.com, notexample.com');
    $fake = new FakeCloudflare(null, [ACF_ZD_A => 'example.com', ACF_ZD_B => 'eu.example.com']);

    $result = (new ZoneDetector($zones, acfEdgeTokens(), new Client('tok', $fake)))->run();

    expect($result['status'])->toBe('ok')
        ->and($result['unmatched'])->toBe(['notexample.com'])
        ->and(($this->map)('example.com')->stored())->toBe(['default' => '', 'zones' => [
            'deep.eu.example.com' => ACF_ZD_B,
            'example.com' => ACF_ZD_A,
            'shop.example.com' => ACF_ZD_A,
        ]]);
});

it('never replaces an id a person set, and asks nothing when every site has a zone', function () {
    $zones = ($this->map)('example.com, www.example.com');
    $zones->save(['example.com' => ACF_ZD_B]);
    $fake = new FakeCloudflare(null, [ACF_ZD_A => 'example.com']);
    $detector = new ZoneDetector($zones, acfEdgeTokens(), new Client('tok', $fake));

    $detector->run();
    $asked = count($fake->requests);
    $again = $detector->run();

    expect($zones->stored()['zones'])->toBe(['example.com' => ACF_ZD_B, 'www.example.com' => ACF_ZD_A])
        ->and($again['status'])->toBe('nothing')
        ->and($fake->requests)->toHaveCount($asked);

    // A default covers every site.
    $zones->save([], ACF_ZD_B);
    expect($detector->run()['status'])->toBe('nothing');
});

it('reads every page of the list and prefers the active zone of a name', function () {
    $info = static fn (int $page) => ['page' => $page, 'per_page' => 50, 'total_pages' => 2];
    $client = new Client('tok', acfMockHandler([
        acfCfOk([['id' => ACF_ZD_B, 'name' => 'example.com', 'status' => 'moved']], $info(1)),
        acfCfOk([['id' => ACF_ZD_A, 'name' => 'example.com', 'status' => 'active']], $info(2)),
    ], $history));
    $zones = ($this->map)('example.com');

    (new ZoneDetector($zones, acfEdgeTokens(), $client))->run();

    expect($history)->toHaveCount(2)->and($zones->zoneForKey('example.com'))->toBe(ACF_ZD_A);
});

it('writes nothing when Cloudflare refuses or fails', function () {
    $zones = ($this->map)('example.com');
    $run = fn (array $answers) => (new ZoneDetector($zones, acfEdgeTokens(), new Client('tok', acfMockHandler($answers))))->run()['status'];

    expect($run([acfCfError(403, 10000, 'Authentication error')]))->toBe('denied')
        ->and($run([acfCfError(503, 0, 'Service unavailable')]))->toBe('failed')
        ->and((new ZoneDetector($zones, acfEdgeTokens(null), new Client('', acfMockHandler([]))))->run()['status'])->toBe('no_token')
        ->and(is_file($this->file))->toBeFalse();
});

it('gives a multisite domain its own zone when the default zone serves another domain', function () {
    $zones = ($this->map)('shop.example.com, kids.example.org, lost.example.net');
    $zones->save([], ACF_ZD_A);
    $fake = new FakeCloudflare(null, [ACF_ZD_A => 'example.com', ACF_ZD_B => 'example.org']);

    $result = (new ZoneDetector($zones, acfEdgeTokens(), new Client('tok', $fake)))->run();

    // shop keeps the default that serves it; kids gets its own zone; lost has none to get.
    expect($result['status'])->toBe('ok')
        ->and($result['found'])->toBe(['kids.example.org' => 'example.org'])
        ->and($result['unmatched'])->toBe(['lost.example.net'])
        ->and(($this->map)('x.test')->stored())->toBe(['default' => ACF_ZD_A, 'zones' => ['kids.example.org' => ACF_ZD_B]]);
});
