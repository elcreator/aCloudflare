<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Api\TokenPermissions;
use Elcreator\aCloudflare\Http\Controllers\ApiController;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Http\Request;

/** The [key => type] pairs a "create token" link carries. */
function acfLinkKeys(string $set): array
{
    parse_str((string) parse_url(TokenPermissions::link($set), PHP_URL_QUERY), $query);

    return array_column(json_decode($query['permissionGroupKeys'], true), 'type', 'key');
}

it('has a row for every feature the token check probes', function () {
    expect(array_diff(array_keys(TokenCheck::FEATURES), array_keys(TokenPermissions::ROWS)))->toBe([]);
});

it('fills Cloudflare\'s form with the minimal or the extended set', function () {
    parse_str((string) parse_url(TokenPermissions::link(TokenPermissions::MINIMAL), PHP_URL_QUERY), $query);

    expect(TokenPermissions::link(TokenPermissions::MINIMAL))->toStartWith('https://dash.cloudflare.com/profile/api-tokens?permissionGroupKeys=%5B%7B')
        // Required by the template URL of a user token.
        ->and($query)->toMatchArray(['accountId' => '*', 'zoneId' => 'all', 'name' => 'aCloudflare'])
        ->and(acfLinkKeys(TokenPermissions::MINIMAL))->toBe(['zone' => 'read', 'cache' => 'purge', 'cache_settings' => 'edit'])
        ->and(acfLinkKeys(TokenPermissions::FULL))->toMatchArray(acfLinkKeys(TokenPermissions::MINIMAL) + ['zone_settings' => 'edit', 'analytics' => 'read', 'firewall_services' => 'edit'])
        ->and(acfLinkKeys(TokenPermissions::FULL))->toMatchArray(['single_redirect' => 'edit', 'bot_management' => 'edit', 'zone_waf' => 'edit'])
        ->and(acfLinkKeys(TokenPermissions::MINIMAL))->not->toHaveKeys(['zone_settings', 'firewall_services', 'single_redirect', 'bot_management'])
        ->and(acfLinkKeys(TokenPermissions::FULL))->not->toHaveKey('account_settings');
});

it('marks every row a link may miss', function () {
    foreach (TokenPermissions::ROWS as $row) {
        expect($row['link'] === null && $row['sure'])->toBeFalse();
    }
});

it('reports each row from the check, and the rows the check cannot see as unknown', function () {
    $rows = array_column(TokenPermissions::table(['permissions' => ['zone_read' => true, 'cache_purge' => false, 'waf' => null]]), null, 'key');

    expect($rows['zones']['granted'])->toBeTrue()
        ->and($rows['purge']['granted'])->toBeFalse()
        ->and($rows['waf']['granted'])->toBeNull()
        ->and($rows['bots'])->toMatchArray(['granted' => null, 'probed' => false])
        ->and(array_filter(array_column(TokenPermissions::table(null), 'granted'), static fn ($g) => $g !== null))->toBe([]);
});

it('names the row an API path needs', function (string $path, ?string $row) {
    expect(TokenPermissions::forPath($path))->toBe($row);
})->with([
    ['zones/' . ACF_EZ1 . '/purge_cache', 'purge'],
    ['zones/' . ACF_EZ1 . '/rulesets/phases/http_request_cache_settings/entrypoint', 'cache_rules'],
    ['zones/' . ACF_EZ1 . '/rulesets/phases/http_response_cache_settings/entrypoint', 'cache_rules'],
    ['zones/' . ACF_EZ1 . '/rulesets/phases/http_request_dynamic_redirect/entrypoint', 'redirects'],
    ['zones/' . ACF_EZ1 . '/rulesets/phases/http_ratelimit/entrypoint', 'waf'],
    ['zones/' . ACF_EZ1 . '/rulesets/phases/http_request_firewall_custom/entrypoint', 'waf'],
    ['zones/' . ACF_EZ1 . '/firewall/access_rules/rules', 'ip_actions'],
    ['zones/' . ACF_EZ1 . '/bot_management', 'bots'],
    ['zones/' . ACF_EZ1 . '/settings/security_level', 'settings_doctor'],
    ['zones/' . ACF_EZ1 . '/cache/tiered_cache_smart_topology_enable', 'settings_doctor'],
    ['accounts/' . FakeCloudflare::ACCOUNT_ID . '/rum/site_info', 'rum'],
    ['zones', 'zones'],
    ['zones/' . ACF_EZ1, 'zones'],
    // A single rule names no phase: the action's own row is used then.
    ['zones/' . ACF_EZ1 . '/rulesets/abc/rules/def', null],
    ['graphql', null],
]);

it('points a missing row at the token list, where an existing token is edited', function () {
    expect(TokenPermissions::fix('bots'))->toBe([
        'key' => 'bots',
        'label' => 'Zone → Bot Management → Edit',
        'edit' => 'https://dash.cloudflare.com/profile/api-tokens',
        'create' => TokenPermissions::link(TokenPermissions::FULL),
    ])
        ->and(TokenPermissions::fix('nope'))->toBeNull()
        ->and(TokenPermissions::missing(TokenPermissions::table(['permissions' => ['zone_read' => true, 'cache_purge' => false, 'waf' => false]])))
        ->toBe(['Zone → Cache Purge → Purge', 'Zone → Zone WAF → Edit']);
});

describe('a refusal on the page', function () {
    beforeEach(function () {
        $this->app = acfReset();
        $_SESSION = ['_token' => 'csrf-perm'];
        AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
        $this->app->instance(TokenStore::class, acfEdgeTokens());
        $this->app->instance(ZoneMap::class, acfEdgeZones([ACF_EZ1]));
        Client::refusals();
    });

    afterEach(function () {
        $_SESSION = [];
    });

    $post = static fn (string $path, array $data = []) => Request::create('https://site.test/manager/modules/abc/' . $path, 'POST', $data, [], [], ['HTTP_X_CSRF_TOKEN' => 'csrf-perm']);
    $json = static fn ($response) => json_decode((string) $response->getContent(), true);

    it('asks for the row Cloudflare refused, with links to the token', function () use ($post, $json) {
        $this->app->instance(Client::HANDLER, new FakeCloudflare(array_diff(FakeCloudflare::ALL_PERMISSIONS, ['bot_management']), [ACF_EZ1 => 'example.com']));

        $bots = $json((new ApiController())->setToggle($post('security/toggle', ['zone' => ACF_EZ1, 'key' => 'bot_fight_mode', 'enabled' => '1'])));
        $hotlink = $json((new ApiController())->setToggle($post('security/toggle', ['zone' => ACF_EZ1, 'key' => 'hotlink_protection', 'enabled' => '1'])));

        expect($bots['toggle']['status'])->toBe('read_only')
            ->and($bots['permission'])->toMatchArray(['key' => 'bots', 'label' => 'Zone → Bot Management → Edit', 'edit' => TokenPermissions::TOKENS])
            ->and($bots['permission']['message'])->toContain('Zone → Bot Management → Edit')
            ->and($hotlink)->not->toHaveKey('permission');
    });

    it('takes the row from the refused path, also on a refusal that is an error answer', function () use ($post, $json) {
        $this->app->instance(Client::HANDLER, new FakeCloudflare(array_diff(FakeCloudflare::ALL_PERMISSIONS, ['firewall_services']), [ACF_EZ1 => 'example.com']));

        $response = (new ApiController())->placeIp($post('security/ip/place', ['ip' => '198.51.100.7', 'mode' => 'block']));

        expect($response->getStatusCode())->toBe(422)
            ->and($json($response)['permission']['key'])->toBe('ip_actions');
    });

    it('says nothing about permissions when nothing was refused', function () use ($post, $json) {
        $this->app->instance(Client::HANDLER, new FakeCloudflare(null, [ACF_EZ1 => 'example.com']));

        $answer = $json((new ApiController())->setToggle($post('security/toggle', ['zone' => ACF_EZ1, 'key' => 'bot_fight_mode', 'enabled' => '1'])));

        expect($answer['toggle']['status'])->toBe('set')
            ->and($answer)->not->toHaveKey('permission')
            ->and(Client::refusals())->toBe([]);
    });

    it('does not blame a permission when the token itself is bad', function () {
        $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);

        try {
            (new Client('invalid-token', $fake))->get('zones/' . ACF_EZ1 . '/bot_management', [], false);
        } catch (\Elcreator\aCloudflare\Api\ApiException) {
        }

        expect(Client::refusals())->toBe([]);
    });

    it('leaves the token check to the permission table', function () use ($post, $json) {
        $this->app->instance(Client::HANDLER, new FakeCloudflare(['zone_read'], [ACF_EZ1 => 'example.com']));

        expect($json((new ApiController())->checkToken($post('token/check'))))->not->toHaveKey('permission');
    });
});

it('lets the demo simulator grant fewer permissions', function () {
    config(['cms.settings.aCloudflare.api.fake_api' => true, 'cms.settings.aCloudflare.api.fake_permissions' => ['zone_read']]);
    $client = new Client('tok', Client::handler());

    try {
        $client->post('zones/' . FakeCloudflare::ZONE_ID . '/purge_cache', ['files' => ['https://example.com/']], false);
        $refused = null;
    } catch (\Elcreator\aCloudflare\Api\ApiException $e) {
        $refused = $e;
    }

    expect($client->get('zones', [], false)->result)->not->toBe([])
        ->and($refused?->isAuthError())->toBeTrue()
        ->and(Client::refusals())->toBe(['zones/' . FakeCloudflare::ZONE_ID . '/purge_cache']);

    config(['cms.settings.aCloudflare.api.fake_api' => false, 'cms.settings.aCloudflare.api.fake_permissions' => null]);
});

it('turns the group of every permission row on the page into a copy button for Cloudflare\'s search', function () {
    $app = acfReset();
    $_SESSION = ['_token' => 'csrf'];
    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    acfViews($app);
    $page = (string) (new \Elcreator\aCloudflare\Http\Controllers\PageController())->index(Request::create('https://site.test/manager/modules/abc/'));

    expect(preg_match('~var ROW = /(.+)/g;~', $page, $m))->toBe(1);
    $pattern = '~' . $m[1] . '~u';

    foreach (TokenPermissions::ROWS as $row) {
        expect(preg_match($pattern, implode(' → ', $row['row']), $found))->toBe(1)
            ->and($found[3])->toBe($row['row'][1]);
    }

    expect(preg_match($pattern, 'Give it Zone -> Zone Settings -> Edit for fixes', $found))->toBe(1)
        ->and($found[3])->toBe('Zone Settings')
        ->and(preg_match($pattern, 'Flexible -> Full -> Strict'))->toBe(0)
        ->and($page)->toContain('function markRows(root)')
        ->and($page)->toContain('Copy, then paste it into the permission search')
        ->and($page)->toContain('under Account permissions, not Zone')
        ->and(preg_match($pattern, 'Account → Account Settings → Edit', $found))->toBe(1)
        ->and($found[1])->toBe('Account');
});
