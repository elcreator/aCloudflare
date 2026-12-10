<?php

namespace Elcreator\aCloudflare\Api;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as HttpResponse;
use Psr\Http\Message\RequestInterface;

/**
 * A Guzzle handler answering like Cloudflare API v4, for the demo and CI (`api.fake_api`).
 *
 * Being a handler, not a client double, it sends every call through the real `Client` code. It
 * knows the endpoints the package uses, keeps purges in memory and refuses with Cloudflare's own
 * codes: 1000 for a bearer containing "invalid", 10000 for a permission it was built without,
 * 7003 for an unknown zone, 7000 for an unknown route.
 */
final class FakeCloudflare
{
    public const ZONE_ID = '0123456789abcdef0123456789abcdef';

    public const ALL_PERMISSIONS = ['zone_read', 'cache_purge', 'cache_rules', 'zone_settings', 'waf', 'firewall_services', 'analytics'];

    /** @var list<array{method: string, path: string, body: mixed}> */
    public array $requests = [];

    /** @var list<array{zone: string, body: mixed}> */
    public array $purges = [];

    /** @var array<string, string> zone id => name */
    private array $zones;

    /**
     * @param list<string>|null $permissions granted permissions; null grants all
     * @param array<string, string>|null $zones zone id => zone name
     */
    public function __construct(private ?array $permissions = null, ?array $zones = null)
    {
        $this->permissions ??= self::ALL_PERMISSIONS;
        $this->zones = $zones ?? [self::ZONE_ID => 'example.com'];
    }

    public function __invoke(RequestInterface $request, array $options = []): PromiseInterface
    {
        $path = trim(preg_replace('#^.*?/client/v4#', '', $request->getUri()->getPath()) ?? '', '/');
        $method = strtoupper($request->getMethod());
        $body = json_decode((string) $request->getBody(), true);
        $this->requests[] = ['method' => $method, 'path' => $path, 'body' => $body];

        if (str_contains($request->getHeaderLine('Authorization'), 'invalid')) {
            return Create::promiseFor(self::error(401, 1000, 'Invalid API Token'));
        }

        parse_str($request->getUri()->getQuery(), $query);

        return Create::promiseFor($this->route($method, $path, is_array($query) ? $query : [], $body));
    }

    private function route(string $method, string $path, array $query, mixed $body): HttpResponse
    {
        if ($method === 'GET' && $path === 'ips') {
            $bundled = require dirname(__DIR__, 2) . '/resources/cloudflare-ips.php';

            return self::ok(['ipv4_cidrs' => $bundled['ipv4'], 'ipv6_cidrs' => $bundled['ipv6'], 'etag' => 'fake']);
        }

        if ($method === 'GET' && $path === 'user/tokens/verify') {
            return self::ok(['id' => 'f0e1d2c3b4a5968778695a4b3c2d1e0f', 'status' => 'active']);
        }

        if ($path === 'graphql') {
            $zone = (string) ($body['variables']['zone'] ?? '');

            return $this->allows('analytics')
                ? self::json(200, ['data' => ['viewer' => ['zones' => isset($this->zones[$zone]) ? [['zoneTag' => $zone]] : []]], 'errors' => null])
                : self::json(200, ['data' => null, 'errors' => [['message' => 'not authorized for that account', 'extensions' => ['code' => 'authz']]]]);
        }

        if ($method === 'GET' && $path === 'zones') {
            return $this->allows('zone_read') ? $this->zoneList($query) : self::denied();
        }

        if (!preg_match('#^zones/([^/]+)(?:/(.*))?$#', $path, $match)) {
            return self::error(404, 7000, 'No route for that URI');
        }

        $zone = $match[1];
        $rest = $match[2] ?? '';

        if (!isset($this->zones[$zone])) {
            return self::error(400, 7003, 'Could not route to /zones/' . $zone . ', perhaps your object identifier is invalid?');
        }

        return match (true) {
            $rest === '' && $method === 'GET' => $this->allows('zone_read') ? self::ok($this->zone($zone)) : self::denied(),
            $rest === 'purge_cache' && $method === 'POST' => $this->purge($zone, $body),
            str_starts_with($rest, 'rulesets/phases/http_request_cache_settings') => $this->allows('cache_rules') ? self::noRuleset() : self::denied(),
            str_starts_with($rest, 'rulesets/phases/http_request_firewall_custom') => $this->allows('waf') ? self::noRuleset() : self::denied(),
            str_starts_with($rest, 'settings') => $this->allows('zone_settings') ? self::ok(['id' => basename($rest), 'value' => 'full', 'editable' => true]) : self::denied(),
            str_starts_with($rest, 'firewall/access_rules') => $this->allows('firewall_services') ? self::ok([], ['page' => 1, 'per_page' => 1, 'count' => 0, 'total_count' => 0, 'total_pages' => 1]) : self::denied(),
            default => self::error(404, 7000, 'No route for that URI'),
        };
    }

    private function purge(string $zone, mixed $body): HttpResponse
    {
        if (!$this->allows('cache_purge')) {
            return self::denied();
        }

        $body = is_array($body) ? $body : [];
        $files = $body['files'] ?? null;

        if (empty($body['purge_everything']) && (!is_array($files) || $files === [])) {
            return self::error(400, 1012, 'Request must contain one of "purge_everything", "files", "tags", "hosts" or "prefixes"');
        }

        if (is_array($files) && count($files) > 30) {
            return self::error(400, 1004, 'You may purge a maximum of 30 files per request');
        }

        $this->purges[] = ['zone' => $zone, 'body' => $body];

        return self::ok(['id' => bin2hex(random_bytes(16))]);
    }

    private function zoneList(array $query): HttpResponse
    {
        $perPage = max(1, (int) ($query['per_page'] ?? 20));
        $page = max(1, (int) ($query['page'] ?? 1));
        $all = array_map(fn ($id) => $this->zone($id), array_keys($this->zones));

        if (isset($query['name'])) {
            $all = array_values(array_filter($all, static fn ($z) => $z['name'] === $query['name']));
        }

        return self::ok(array_slice($all, ($page - 1) * $perPage, $perPage), [
            'page' => $page,
            'per_page' => $perPage,
            'count' => count(array_slice($all, ($page - 1) * $perPage, $perPage)),
            'total_count' => count($all),
            'total_pages' => max(1, (int) ceil(count($all) / $perPage)),
        ]);
    }

    /** @return array<string, mixed> */
    private function zone(string $id): array
    {
        return ['id' => $id, 'name' => $this->zones[$id], 'status' => 'active', 'plan' => ['name' => 'Free Website']];
    }

    private function allows(string $permission): bool
    {
        return in_array($permission, (array) $this->permissions, true);
    }

    private static function noRuleset(): HttpResponse
    {
        return self::error(404, 10003, 'Could not find entrypoint ruleset in the given phase');
    }

    private static function denied(): HttpResponse
    {
        return self::error(403, 10000, 'Authentication error');
    }

    private static function ok(mixed $result, ?array $info = null): HttpResponse
    {
        $body = ['success' => true, 'errors' => [], 'messages' => [], 'result' => $result];

        if ($info !== null) {
            $body['result_info'] = $info;
        }

        return self::json(200, $body);
    }

    private static function error(int $status, int $code, string $message): HttpResponse
    {
        return self::json($status, ['success' => false, 'errors' => [['code' => $code, 'message' => $message]], 'messages' => [], 'result' => null]);
    }

    private static function json(int $status, array $body): HttpResponse
    {
        return new HttpResponse($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
