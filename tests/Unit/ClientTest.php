<?php

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;

const ACF_TOKEN = 'tok-SECRET-0123456789abcdefghij';

beforeEach(function () {
    acfReset();
});

function acfCaught(callable $call): ApiException
{
    try {
        $call();
    } catch (ApiException $e) {
        return $e;
    }

    throw new RuntimeException('No ApiException thrown');
}

it('sends the bearer token to the configured base URL and unwraps the envelope', function () {
    $client = new Client(ACF_TOKEN, acfMockHandler([acfCfOk(['id' => 'z1'])], $history), 'https://cf.test/client/v4');

    $response = $client->get('/zones/z1', ['a' => 'b']);

    expect($response->result)->toBe(['id' => 'z1'])
        ->and((string) $history[0]->getUri())->toBe('https://cf.test/client/v4/zones/z1?a=b')
        ->and($history[0]->getHeaderLine('Authorization'))->toBe('Bearer ' . ACF_TOKEN);
});

it('follows result_info pages', function () {
    $client = new Client(ACF_TOKEN, acfMockHandler([
        acfCfOk([['id' => 1], ['id' => 2]], ['page' => 1, 'total_pages' => 2]),
        acfCfOk([['id' => 3]], ['page' => 2, 'total_pages' => 2]),
    ], $history));

    expect($client->paginate('zones', [], 2))->toBe([['id' => 1], ['id' => 2], ['id' => 3]])
        ->and($history[1]->getUri()->getQuery())->toBe('page=2&per_page=2');
});

it('turns errors[].code into an exception and logs it with the code', function () {
    $client = new Client(ACF_TOKEN, acfMockHandler([acfCfError(403, 10000, 'Authentication error')]));

    $e = acfCaught(fn () => $client->get('zones/z1/settings/ssl'));

    expect($e->getCode())->toBe(10000)
        ->and($e->httpStatus)->toBe(403)
        ->and($e->isAuthError())->toBeTrue()
        ->and($e->isTransient())->toBeFalse()
        ->and(AcfTestCore::$events)->toHaveCount(1)
        ->and(AcfTestCore::$events[0][1])->toBe(3)
        ->and(AcfTestCore::$events[0][2])->toContain('Cloudflare error 10000 (HTTP 403) on GET /zones/z1/settings/ssl')
        ->and(AcfTestCore::$events[0][3])->toBe('aCloudflare');
});

it('reads rate limits from the answer: 429 with Retry-After', function () {
    $client = new Client(ACF_TOKEN, acfMockHandler([acfCfError(429, 971, 'Please wait and consider throttling your request speed', ['Retry-After' => '42'])]));

    $e = acfCaught(fn () => $client->post('zones/z1/purge_cache', ['files' => ['https://example.com/']]));

    expect($e->isRateLimited())->toBeTrue()
        ->and($e->isTransient())->toBeTrue()
        ->and($e->retryAfter)->toBe(42)
        ->and(AcfTestCore::$events[0][1])->toBe(2)
        ->and(AcfTestCore::$events[0][2])->toContain('retry after 42s');
});

it('reads a limit named in the error message instead of hardcoding it', function () {
    $client = new Client(ACF_TOKEN, acfMockHandler([acfCfError(400, 1004, 'You may purge a maximum of 30 files per request')]));

    $e = acfCaught(fn () => $client->post('zones/z1/purge_cache', ['files' => []]));

    expect($e->limit())->toBe(30)->and($e->getCode())->toBe(1004)->and($e->isAuthError())->toBeFalse();
});

it('stays quiet when asked, and handles non-JSON answers', function () {
    $client = new Client(ACF_TOKEN, acfMockHandler([new GuzzleHttp\Psr7\Response(502, [], '<html>Bad gateway</html>')]));

    $e = acfCaught(fn () => $client->get('zones', [], false));

    expect($e->getCode())->toBe(0)->and($e->httpStatus)->toBe(502)->and($e->isTransient())->toBeTrue()
        ->and(AcfTestCore::$events)->toBe([]);
});

it('scrubs the token from network failures before logging them', function () {
    $client = new Client(ACF_TOKEN, acfMockHandler([
        new ConnectException('cURL error 7 with ' . ACF_TOKEN, new Request('GET', 'zones')),
    ]));

    $e = acfCaught(fn () => $client->get('zones'));

    expect($e->getMessage())->not->toContain(ACF_TOKEN)
        ->and($e->httpStatus)->toBe(0)
        ->and(AcfTestCore::$events[0][2])->not->toContain(ACF_TOKEN)
        ->and(AcfTestCore::$events[0][2])->toContain('[token]');
});

it('reads GraphQL errors, recognising refused access', function () {
    $client = new Client(ACF_TOKEN, acfMockHandler([
        acfCf(200, ['data' => null, 'errors' => [['message' => 'not authorized for that account', 'extensions' => ['code' => 'authz']]]]),
        acfCf(200, ['data' => ['viewer' => ['zones' => []]], 'errors' => null]),
    ]));

    $e = acfCaught(fn () => $client->graphql('{ viewer { zones { zoneTag } } }', [], false));

    expect($e->isAuthError())->toBeTrue()
        ->and($client->graphql('{ viewer { zones { zoneTag } } }'))->toBe(['viewer' => ['zones' => []]]);
});

it('takes its transport from the container, or the fake when fake_api is on', function () {
    expect(Client::handler())->toBeNull();

    $handler = acfMockHandler([]);
    Illuminate\Container\Container::getInstance()->instance(Client::HANDLER, $handler);
    expect(Client::handler())->toBe($handler);

    config(['cms.settings.aCloudflare.api.fake_api' => true]);
    expect(Client::handler())->toBeInstanceOf(FakeCloudflare::class);
});

it('answers like Cloudflare through the fake transport', function () {
    $fake = new FakeCloudflare();
    $client = new Client(ACF_TOKEN, $fake);

    expect($client->get('user/tokens/verify')->result['status'])->toBe('active')
        ->and($client->paginate('zones')[0]['id'])->toBe(FakeCloudflare::ZONE_ID)
        ->and($client->post('zones/' . FakeCloudflare::ZONE_ID . '/purge_cache', ['purge_everything' => true])->result)->toHaveKey('id')
        ->and($fake->purges)->toHaveCount(1)
        ->and(acfCaught(fn () => $client->get('zones/' . str_repeat('9', 32), [], false))->getCode())->toBe(7003)
        ->and(acfCaught(fn () => (new Client('invalid-token', $fake))->get('user/tokens/verify', [], false))->getCode())->toBe(1000);
});
