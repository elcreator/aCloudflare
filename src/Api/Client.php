<?php

namespace Elcreator\aCloudflare\Api;

use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\TokenStore;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\HandlerStack;
use Illuminate\Container\Container;
use Psr\Http\Message\ResponseInterface;

/**
 * Cloudflare API v4 over Guzzle (the CMS core ships it; it is not in this package's `require`).
 *
 * Transport, first match: `api.fake_api` in config uses `FakeCloudflare` (demo, CI); a Guzzle
 * handler bound in the container as `aCloudflare.http.handler` (tests: a `MockHandler`); else
 * Guzzle's default network handler.
 *
 * Every failure becomes an `ApiException` carrying the Cloudflare error code, and is written to
 * the event log with that code unless the caller asked for quiet (permission probes expect
 * refusals). The token is scrubbed from every logged and thrown message.
 */
final class Client
{
    public const HANDLER = 'aCloudflare.http.handler';

    public const LOG_SOURCE = 'aCloudflare';

    private Guzzle $http;

    /**
     * Paths Cloudflare refused for lack of a permission (or a bad token) since the last
     * {@see refusals()} reset: the manager turns them into "add this row to the token".
     *
     * @var list<string>
     */
    private static array $refused = [];

    public function __construct(
        #[\SensitiveParameter] private string $token,
        ?callable $handler = null,
        ?string $baseUrl = null,
    ) {
        $options = [
            'base_uri' => rtrim($baseUrl ?? Config::apiBaseUrl(), '/') . '/',
            'http_errors' => false,
            'connect_timeout' => Config::connectTimeout(),
            'timeout' => Config::timeout(),
            'headers' => [
                'Accept' => 'application/json',
                'User-Agent' => 'aCloudflare (Evolution CMS)',
            ],
        ];

        // No token: no header at all (GET /ips needs none, and an empty bearer is malformed).
        if ($token !== '') {
            $options['headers']['Authorization'] = 'Bearer ' . $token;
        }

        if ($handler !== null) {
            $options['handler'] = HandlerStack::create($handler);
        }

        $this->http = new Guzzle($options);
    }

    /** A client with the stored token and the configured transport. */
    public static function make(?TokenStore $tokens = null): self
    {
        $token = (string) ($tokens ?? new TokenStore())->get();

        return new self($token, self::handler());
    }

    /** The configured transport, or null for Guzzle's default. */
    public static function handler(): ?callable
    {
        if (Config::fakeApi()) {
            return new FakeCloudflare(Config::fakePermissions());
        }

        try {
            $container = Container::getInstance();

            if ($container->bound(self::HANDLER)) {
                $handler = $container->make(self::HANDLER);

                return is_callable($handler) ? $handler : null;
            }
        } catch (\Throwable) {
            // No container: the default handler.
        }

        return null;
    }

    /** @param array<string, mixed> $query */
    public function get(string $path, array $query = [], bool $log = true): Response
    {
        return $this->request('GET', $path, $query, null, $log);
    }

    /** @param array<string, mixed>|null $json */
    public function post(string $path, ?array $json = null, bool $log = true): Response
    {
        return $this->request('POST', $path, [], $json, $log);
    }

    /** @param array<string, mixed>|null $json */
    public function put(string $path, ?array $json = null, bool $log = true): Response
    {
        return $this->request('PUT', $path, [], $json, $log);
    }

    /** @param array<string, mixed>|null $json */
    public function patch(string $path, ?array $json = null, bool $log = true): Response
    {
        return $this->request('PATCH', $path, [], $json, $log);
    }

    public function delete(string $path, bool $log = true): Response
    {
        return $this->request('DELETE', $path, [], null, $log);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $json
     * @throws ApiException
     */
    public function request(string $method, string $path, array $query = [], ?array $json = null, bool $log = true): Response
    {
        $method = strtoupper($method);
        $path = ltrim($path, '/');
        $options = [];

        if ($query !== []) {
            $options['query'] = $query;
        }

        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            $response = $this->http->request($method, $path, $options);
        } catch (\Throwable $e) {
            $this->fail(new ApiException($this->scrub($e->getMessage()), 0, 0, [], $method, $path), $log);
        }

        $status = $response->getStatusCode();
        $body = json_decode((string) $response->getBody(), true);
        $retryAfter = self::retryAfter($response);

        if (!is_array($body) || !array_key_exists('success', $body)) {
            $message = 'HTTP ' . $status . ': no Cloudflare envelope in the answer';
            $this->fail(new ApiException($message, 0, $status, [], $method, $path, $retryAfter), $log);
        }

        if ($body['success'] !== true || $status >= 400) {
            $errors = $this->errors($body['errors'] ?? []);
            $code = $errors[0]['code'] ?? 0;
            $message = $errors !== []
                ? implode('; ', array_map(static fn ($e) => $e['code'] . ' ' . $e['message'], $errors))
                : 'HTTP ' . $status;

            $this->fail(new ApiException($this->scrub($message), $code, $status, $errors, $method, $path, $retryAfter), $log);
        }

        return new Response(
            $status,
            $body['result'] ?? null,
            is_array($body['result_info'] ?? null) ? $body['result_info'] : [],
            is_array($body['messages'] ?? null) ? $body['messages'] : [],
            $response->getHeaders(),
        );
    }

    /**
     * Every item of a paginated list (`page`/`per_page`, stopping at `result_info.total_pages`).
     *
     * @param array<string, mixed> $query
     * @return list<mixed>
     * @throws ApiException
     */
    public function paginate(string $path, array $query = [], int $perPage = 50, int $maxPages = 100): array
    {
        $items = [];
        $page = 1;

        do {
            $response = $this->get($path, ['page' => $page, 'per_page' => $perPage] + $query);
            $result = is_array($response->result) ? $response->result : [];
            array_push($items, ...array_values($result));
            $page++;
        } while ($page <= $response->totalPages() && $page <= $maxPages && $result !== []);

        return $items;
    }

    /**
     * A GraphQL Analytics query. Its envelope differs from v4: `{data, errors[{message,
     * extensions.code}]}`, with HTTP 200 even when access is refused.
     *
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     * @throws ApiException
     */
    public function graphql(string $query, array $variables = [], bool $log = true): array
    {
        try {
            $response = $this->http->request('POST', 'graphql', ['json' => ['query' => $query, 'variables' => (object) $variables]]);
        } catch (\Throwable $e) {
            $this->fail(new ApiException($this->scrub($e->getMessage()), 0, 0, [], 'POST', 'graphql'), $log);
        }

        $status = $response->getStatusCode();
        $body = json_decode((string) $response->getBody(), true);

        if (!is_array($body)) {
            $this->fail(new ApiException('HTTP ' . $status . ': no GraphQL answer', 0, $status, [], 'POST', 'graphql', self::retryAfter($response)), $log);
        }

        $errors = is_array($body['errors'] ?? null) ? $body['errors'] : [];

        if ($errors !== [] || $status >= 400) {
            $auth = in_array($status, [401, 403], true);
            $messages = [];

            foreach ($errors as $error) {
                $message = (string) ($error['message'] ?? '');
                $extension = strtolower((string) ($error['extensions']['code'] ?? ''));
                $auth = $auth || $extension === 'authz' || preg_match('/not authori[sz]ed|authz|permission/i', $message) === 1;
                $messages[] = ['code' => 0, 'message' => $this->scrub($message)];
            }

            $text = $messages !== [] ? implode('; ', array_column($messages, 'message')) : 'HTTP ' . $status;
            $this->fail(new ApiException($this->scrub($text), 0, $status, $messages, 'POST', 'graphql', self::retryAfter($response), $auth), $log);
        }

        return is_array($body['data'] ?? null) ? $body['data'] : [];
    }

    /**
     * The refused paths, then forgotten.
     *
     * @return list<string>
     */
    public static function refusals(): array
    {
        $refused = self::$refused;
        self::$refused = [];

        return $refused;
    }

    private function fail(ApiException $e, bool $log): never
    {
        // GraphQL refuses datasets a plan lacks the same way: GraphQl decides what is a missing permission.
        // A bad token (401, 1000 invalid, 6003/6111 malformed) lacks no permission: the token check says so.
        if ($e->isAuthError() && $e->path !== 'graphql' && $e->httpStatus !== 401
            && !in_array($e->getCode(), [1000, 6003, 6111], true) && count(self::$refused) < 20) {
            self::$refused[] = $e->path;
        }

        if ($log) {
            self::log($e);
        }

        throw $e;
    }

    /** One event-log line per failure, led by the Cloudflare code so it can be searched. */
    public static function log(ApiException $e): void
    {
        $line = sprintf(
            'Cloudflare error %d (HTTP %d) on %s /%s: %s%s',
            $e->getCode(),
            $e->httpStatus,
            $e->method,
            $e->path,
            $e->getMessage(),
            $e->retryAfter !== null ? ' (retry after ' . $e->retryAfter . 's)' : ''
        );

        try {
            if (function_exists('evo')) {
                evo()->logEvent(0, $e->isTransient() ? 2 : 3, $line, self::LOG_SOURCE);
            }
        } catch (\Throwable) {
            // Logging must never turn a failed call into a crash.
        }
    }

    private function scrub(string $text): string
    {
        return $this->token !== '' ? str_replace($this->token, '[token]', $text) : $text;
    }

    /** @return list<array{code: int, message: string}> */
    private function errors(mixed $errors): array
    {
        $list = [];

        foreach (is_array($errors) ? $errors : [] as $error) {
            if (is_array($error)) {
                $list[] = ['code' => (int) ($error['code'] ?? 0), 'message' => $this->scrub((string) ($error['message'] ?? ''))];
            }
        }

        return $list;
    }

    private static function retryAfter(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaderLine('Retry-After'));

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $time = strtotime($value);

        return $time !== false ? max(0, $time - time()) : null;
    }
}
