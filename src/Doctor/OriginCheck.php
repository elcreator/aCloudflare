<?php

namespace Elcreator\aCloudflare\Doctor;

use Closure;
use Elcreator\aCloudflare\Images\Quota;
use Elcreator\aCloudflare\Origin\CertificateCheck;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Security\Turnstile;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\EdgeEnvironment;
use Elcreator\aCloudflare\Support\EdgeRanges;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\WhatSiteSees;
use Elcreator\aCloudflare\Zones\ZoneMap;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\TransferStats;
use Illuminate\Container\Container;

/**
 * How the origin and the CMS look from Cloudflare's side.
 *
 * `local()` reads only this process (no network): the site URL CLI workers build purges with,
 * FrankenPHP worker mode, whether the real visitor IP is on and visible, and login throttling that
 * shared Cloudflare addresses would break. `network()` fetches the site through the edge
 * with a plain Guzzle client (never `Api\Client`: the Cloudflare token must not go to the site),
 * looks up the www name, and stores the outcome in acf_state `network_check`.
 *
 * Every item is `{key, status: ok|warn|bad|info|unknown, text, snippet?}`; texts use literal lang
 * keys. `network()` also checks the origin certificate and the cfImage quota.
 */
class OriginCheck
{
    public const STATE = 'network_check';

    /** The site URL a console process last saw (written by `cloudflare:doctor`). */
    public const CLI_STATE = 'cli_site_url';

    /** A Guzzle handler for the site fetches (tests bind a MockHandler). */
    public const HANDLER = 'aCloudflare.origin.handler';

    public const THROTTLE = 'EvolutionCMS\Auth\Pipes\EnsureNotThrottled';


    /** @var Closure(string): bool */
    private Closure $resolves;

    /** @var callable|null a Guzzle handler for the site fetches */
    private $handler;

    /** @var Closure(string): array{local: list<string>, dns: list<string>} */
    private Closure $addresses;

    /** Test seam: whether fetches can be pinned to an address (cURL), null = detect. */
    public static ?bool $pinnable = null;

    /** @var array{0: string, 1: string, 2: int}|null host, the Cloudflare address every later fetch connects to, the site URL's port */
    private ?array $pinned = null;

    /**
     * @param array<string, mixed>|null $server `$_SERVER` of the request (tests pass their own)
     * @param (Closure(string): bool)|null $resolves whether a host name has an address
     * @param (Closure(string): array{local: list<string>, dns: list<string>})|null $addresses a host's
     *     addresses as this server resolves it (`local`, hosts file included) and as DNS answers (`dns`)
     */
    public function __construct(
        private ?array $server = null,
        ?callable $handler = null,
        ?Closure $resolves = null,
        private ?bool $console = null,
        ?Closure $addresses = null,
    ) {
        $this->handler = $handler;
        $this->resolves = $resolves ?? static fn (string $host): bool => @gethostbynamel($host) !== false
            || (function_exists('dns_get_record') && !empty(@dns_get_record($host, DNS_CNAME | DNS_AAAA)));
        $this->addresses = $addresses ?? static function (string $host): array {
            $dns = [];

            // dns_get_record asks the DNS servers directly, so a hosts file entry does not show here.
            foreach ((function_exists('dns_get_record') ? @dns_get_record($host, DNS_A | DNS_AAAA) : []) ?: [] as $record) {
                $dns[] = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
            }

            return ['local' => array_values(@gethostbynamel($host) ?: []), 'dns' => array_values(array_filter($dns))];
        };
    }

    /** The container's instance when one is bound (tests), else a default one. */
    public static function make(): self
    {
        try {
            $container = Container::getInstance();

            if ($container->bound(self::class)) {
                return $container->make(self::class);
            }
        } catch (\Throwable) {
        }

        return new self();
    }

    /** In a console process: remember the site URL it builds purges with, for the web page. */
    public function recordCli(): void
    {
        if (!$this->console()) {
            return;
        }

        $url = defined('EVO_SITE_URL') ? (string) constant('EVO_SITE_URL') : '';

        try {
            State::put(self::CLI_STATE, ['url' => $url, 'at' => date(DATE_ATOM)]);
        } catch (\Throwable) {
            // Not migrated yet.
        }
    }

    /** @return list<array{key: string, status: string, text: string}> */
    public function local(): array
    {
        $items = [$this->siteUrl()];
        $site = $this->console() ? null : WhatSiteSees::report($this->server(), EdgeRanges::load(), EdgeSettings::enabled());

        if ($site !== null && $site['worker_mode']) {
            $items[] = self::item('worker', 'warn', 'origin_worker_mode');
        }

        $items[] = $this->realIp($site);
        if (($throttle = $this->throttle($site)) !== null) {
            $items[] = $throttle;
        }

        if (($captcha = self::captcha()) !== null) {
            $items[] = $captcha;
        }

        return $items;
    }

    /**
     * Fetch the home page through the edge and over plain http, and resolve the www name.
     *
     * @return array{checked_at: string, url: string, items: list<array{key: string, status: string, text: string}>}
     */
    public function network(): array
    {
        $url = (new UrlBuilder())->siteUrl();
        $host = ZoneMap::host($url);
        $items = [];

        if ($host === '' || UrlBuilder::isLocal($host)) {
            $items[] = self::item('fetch', 'unknown', 'origin_net_local', ['url' => $url]);
        } else {
            $items = [...$items, ...$this->fetchHome($url), $this->httpRedirect($host), $this->www($host)];

            try {
                $items = [...$items, ...(new CertificateCheck())->check($host)];
            } catch (\Throwable) {
            }
        }

        // Said plainly rather than guessed: a fetch from the origin itself proves nothing about its firewall.
        $items[] = self::item('not_checked', 'info', 'origin_net_not_checked', [], 'firewall');
        $items = [...$items, ...self::images()];

        $result = ['checked_at' => date(DATE_ATOM), 'url' => $url, 'items' => $items];

        try {
            State::put(self::STATE, $result);
        } catch (\Throwable) {
        }

        return $result;
    }

    /**
     * Whether cfImage transforms (mode, and per zone the stored `image_resizing` value) and the
     * estimated monthly transformations against the Free quota. Scans the image folders: run on
     * request (network check, CLI), never while a page renders.
     *
     * @param array<string, mixed>|null $quota a `Quota::estimate()` answer (tests), else scanned now
     * @return list<array{key: string, status: string, text: string}>
     */
    public static function images(?array $quota = null): array
    {
        $mode = Config::imagesTransformations();
        $items = [];
        $active = $mode === 'on';

        if ($mode !== 'auto') {
            $items[] = self::item('images', 'info', $mode === 'on' ? 'images_mode_on' : 'images_mode_off');
        } else {
            $state = ZoneDoctor::state();

            foreach (ZoneMap::make()->zoneIds() as $zone) {
                $value = $state[$zone][ZoneDoctor::IMAGES_SETTING] ?? null;
                $active = $active || in_array($value, ['on', 'open'], true);
                $items[] = match (true) {
                    in_array($value, ['on', 'open'], true) => self::item('images:' . $zone, 'ok', 'images_zone_on', ['zone' => $zone]),
                    !isset($state[$zone]) => self::item('images:' . $zone, 'unknown', 'images_zone_unknown', ['zone' => $zone]),
                    // A checked zone whose settings list had no such id (the id is unverified): no advice to enable.
                    $value === null => self::item('images:' . $zone, 'unknown', 'images_zone_unreported', ['zone' => $zone]),
                    default => self::item('images:' . $zone, 'info', 'images_zone_off', ['zone' => $zone, 'value' => $value]),
                };
            }
        }

        // The quota only binds once images actually go through Cloudflare: a site that never uses
        // cfImage, or whose zones have Transformations off, gets a note, not a problem.
        $quota ??= Quota::estimate();
        $items[] = self::item('images_quota', $quota['images'] === 0 || !$active ? 'info' : $quota['status'], $active ? 'images_quota' : 'images_quota_idle', [
            'images' => $quota['images'] . ($quota['capped'] ? '+' : ''),
            'widths' => $quota['widths'],
            'estimate' => $quota['estimate'],
            'quota' => $quota['quota'],
            'percent' => $quota['percent'],
        ]);

        return $items;
    }

    /** @return array{checked_at: string, url: string, items: list<array<string, string>>}|null */
    public static function stored(): ?array
    {
        $stored = State::get(self::STATE);

        return is_array($stored) && is_array($stored['items'] ?? null) ? $stored : null;
    }

    /** @return array{key: string, status: string, text: string} */
    private function siteUrl(): array
    {
        $pinned = Config::purgeSiteUrl();

        if ($pinned !== '' && !UrlBuilder::isLocal(ZoneMap::host($pinned))) {
            return self::item('site_url', 'ok', 'origin_site_url_pinned', ['url' => $pinned]);
        }

        $this->recordCli();
        $seen = State::get(self::CLI_STATE);
        $url = is_array($seen) ? (string) ($seen['url'] ?? '') : '';

        if ($url === '') {
            return self::item('site_url', 'unknown', 'origin_site_url_unknown');
        }

        if (UrlBuilder::isLocal(ZoneMap::host($url))) {
            return self::item('site_url', 'bad', 'origin_site_url_local', ['url' => $url]);
        }

        if (str_starts_with(strtolower($url), 'http://')) {
            return self::item('site_url', 'warn', 'origin_site_url_http', ['url' => $url]);
        }

        return self::item('site_url', 'ok', 'origin_site_url_cli', ['url' => $url]);
    }

    /** @param array<string, mixed>|null $site */
    private function realIp(?array $site): array
    {
        if ($site === null) {
            return self::item('realip', 'unknown', 'origin_realip_cli');
        }

        return match (true) {
            $site['enabled'] && $site['applied'] => self::item('realip', 'ok', 'origin_realip_on', ['ip' => $site['ip']]),
            !$site['enabled'] && $site['peer_is_cloudflare'] => self::item('realip', 'warn', 'origin_realip_suggest', ['peer' => $site['peer']], 'nginx'),
            // On, from Cloudflare, yet not applied: the early hook did not run for this request (worker mode, opcache of an old toggle).
            $site['enabled'] && $site['peer_is_cloudflare'] => self::item('realip', 'bad', 'origin_realip_not_applied', ['peer' => $site['peer']], 'nginx'),
            $site['upstream'] => self::item('realip', 'ok', 'origin_realip_upstream', ['ip' => $site['ip']]),
            $site['enabled'] => self::item('realip', 'info', 'origin_realip_not_proxied'),
            default => self::item('realip', 'info', 'origin_realip_off'),
        };
    }

    /**
     * Core login throttling counts per IP. Whether to use it is not Cloudflare's business, but
     * behind Cloudflare without the real visitor IP it breaks: every visitor shares a handful of
     * Cloudflare addresses and locks the others out. Only that conflict is reported.
     *
     * @param array<string, mixed>|null $site
     */
    private function throttle(?array $site): ?array
    {
        if ($site === null || !self::throttleOn()) {
            return null;
        }

        $visible = ($site['enabled'] && $site['applied']) || $site['upstream'];

        return !$visible && $site['peer_is_cloudflare'] ? self::item('throttle', 'bad', 'origin_throttle_shared') : null;
    }

    /**
     * With Turnstile on, the core image captcha only adds friction: it is checked before the
     * login pipeline (LogInOut::simpleLogin), so recommend turning `use_captcha` off. Never written.
     */
    private static function captcha(): ?array
    {
        try {
            if (!Turnstile::make()->enabled()) {
                return null;
            }

            $captcha = (string) evo()->getConfig('use_captcha') === '1';
        } catch (\Throwable) {
            return null;
        }

        return $captcha
            ? self::item('turnstile', 'warn', 'origin_turnstile_captcha')
            : self::item('turnstile', 'ok', 'origin_turnstile_on');
    }

    /** Whether `cms.auth.pipeline` lists the throttle pipe (flat list or keyed by entry point). */
    public static function throttleOn(): bool
    {
        try {
            $pipeline = config('cms.auth.pipeline', []);
        } catch (\Throwable) {
            return false;
        }

        $found = false;

        array_walk_recursive($pipeline, static function ($value) use (&$found): void {
            $found = $found || (is_string($value) && ltrim($value, '\\') === self::THROTTLE);
        });

        return $found;
    }

    /** @return list<array{key: string, status: string, text: string}> */
    private function fetchHome(string $url): array
    {
        [$response, $error, $connected] = $this->get($url);
        // Asked even after an answer through Cloudflare: a record may mix Cloudflare and origin addresses.
        $route = $this->route(ZoneMap::host($url), $connected);
        $items = [$route['item'] ?? null];

        if ($response === null || !$response->hasHeader('cf-ray')) {
            // This server sends the name to itself (e.g. a hosts entry nginx listens by) while DNS
            // points at Cloudflare: ask Cloudflare's address instead, as a visitor's browser does.
            if (isset($route['edge'])) {
                $port = (int) (parse_url($url, PHP_URL_PORT) ?: (str_starts_with(strtolower($url), 'http://') ? 80 : 443));
                $this->pinned = [ZoneMap::host($url), $route['edge'], $port];
                [$response, $error] = $this->get($url);
            }
        }

        $items = array_values(array_filter($items));

        if ($response === null) {
            $direct = $route !== null && !isset($route['edge']);
            // Straight to the origin, whose certificate is often a Cloudflare Origin CA one: trusted
            // by Cloudflare only. The route item carries the verdict then.
            $certificate = $direct && preg_match('/cURL error 60\b|SSL certificate problem/i', $error) === 1;
            $items[] = self::item('fetch', $direct ? 'unknown' : 'bad', $certificate ? 'origin_net_failed_origin_cert' : 'origin_net_failed', [
                'url' => $url,
                'ip' => $route['ip'] ?? '',
                'error' => $error,
            ]);

            return $items;
        }

        $status = $response->getStatusCode();

        if ($response->hasHeader('cf-ray')) {
            $items[] = self::item('proxied', 'ok', 'origin_net_proxied', ['status' => $status, 'cache' => $response->getHeaderLine('cf-cache-status') ?: '-']);
        } elseif ($route === null || isset($route['edge'])) {
            $items[] = self::item('proxied', 'warn', 'origin_net_not_proxied', ['status' => $status]);
        }

        $cookies = [];

        foreach ($response->getHeader('Set-Cookie') as $line) {
            $cookies[] = trim(explode('=', $line, 2)[0]);
        }

        if ($cookies !== []) {
            $items[] = self::item('cookie', 'warn', 'origin_net_cookie', ['names' => implode(', ', array_unique($cookies))]);
        }

        // A redirect or a challenge page says nothing about the page itself: no "all clear" from it.
        if ($status < 200 || $status >= 300) {
            $items[] = self::item('home', 'warn', 'origin_net_not_page', ['status' => $status, 'location' => $response->getHeaderLine('Location') ?: '-']);

            return $items;
        }

        if ($cookies === []) {
            $items[] = self::item('cookie', 'ok', 'origin_net_no_cookie');
        }

        if (str_starts_with(strtolower($url), 'https://')) {
            $body = (string) $response->getBody();
            $count = preg_match_all('/\b(?:src|srcset|data-src)\s*=\s*["\']\s*http:\/\/|<link\b[^>]*\bhref\s*=\s*["\']\s*http:\/\//i', $body);
            $items[] = $count > 0
                ? self::item('mixed', 'warn', 'origin_net_mixed', ['count' => $count])
                : self::item('mixed', 'ok', 'origin_net_no_mixed');
        }

        return $items;
    }

    /**
     * One GET: the response or null, the error text, and the address it connected to (when the
     * handler reports it).
     *
     * @return array{0: ?\Psr\Http\Message\ResponseInterface, 1: string, 2: ?string}
     */
    private function get(string $url): array
    {
        $connected = null;
        $stats = static function (TransferStats $stats) use (&$connected): void {
            $ip = $stats->getHandlerStats()['primary_ip'] ?? '';
            $connected = is_string($ip) && $ip !== '' ? $ip : $connected;
        };

        try {
            return [$this->http()->request('GET', $url, ['on_stats' => $stats]), '', $connected];
        } catch (\Throwable $e) {
            return [null, mb_substr($e->getMessage(), 0, 200), $connected];
        }
    }

    /**
     * How the site name leads to the origin, or null when it leads only to Cloudflare (or is
     * unknown). DNS answers outside Cloudflare are a problem wherever this fetch went. Otherwise
     * this server's own lookup (hosts file included) is compared with DNS: a local name for the
     * origin is fine (`edge` = the Cloudflare address to ask instead, when fetches can be pinned).
     *
     * @param string|null $connected the address the fetch connected to, when the handler reports it
     * @return array{item: array{key: string, status: string, text: string}, ip: string, edge?: string}|null
     */
    private function route(string $host, ?string $connected): ?array
    {
        try {
            $addresses = ($this->addresses)($host);
        } catch (\Throwable) {
            $addresses = ['local' => [], 'dns' => []];
        }

        $ip = $connected ?? (string) ($addresses['local'][0] ?? '');
        $ranges = EdgeRanges::load();
        $dns = array_values(array_filter((array) ($addresses['dns'] ?? []), 'is_string'));
        $edge = array_values(array_filter($dns, static fn (string $address): bool => EdgeEnvironment::inRanges($address, $ranges)));
        $foreign = array_values(array_diff($dns, $edge));
        $replace = ['host' => $host, 'ip' => $ip, 'dns' => implode(', ', $foreign === [] ? $dns : $foreign)];

        if ($foreign !== []) {
            return ['item' => self::item('route', 'bad', 'origin_net_route_unproxied', $replace), 'ip' => $ip];
        }

        if ($ip === '' || EdgeEnvironment::inRanges($ip, $ranges)) {
            return null;
        }

        if ($edge === []) {
            return ['item' => self::item('route', 'warn', 'origin_net_route_direct', $replace), 'ip' => $ip];
        }

        if (!self::pinnable()) {
            return ['item' => self::item('route', 'info', 'origin_net_route_local_unpinned', $replace), 'ip' => $ip];
        }

        // IPv4 first: a pinned IPv6 address needs brackets and the server may have no IPv6 route.
        usort($edge, static fn (string $a, string $b): int => (int) str_contains($a, ':') <=> (int) str_contains($b, ':'));

        return ['item' => self::item('route', 'info', 'origin_net_route_local', $replace + ['edge' => $edge[0]]), 'ip' => $ip, 'edge' => $edge[0]];
    }

    /** Guzzle picks its cURL handler when these exist; the stream handler cannot pin an address. */
    private static function pinnable(): bool
    {
        return self::$pinnable ?? (defined('CURLOPT_RESOLVE') && function_exists('curl_exec') && function_exists('curl_multi_exec'));
    }

    /** @return array{key: string, status: string, text: string} */
    private function httpRedirect(string $host): array
    {
        try {
            $response = $this->http()->request('GET', 'http://' . $host . '/');
        } catch (\Throwable $e) {
            return self::item('https', 'unknown', 'origin_net_failed', ['url' => 'http://' . $host . '/', 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        $location = $response->getHeaderLine('Location');
        $redirects = $response->getStatusCode() >= 300 && $response->getStatusCode() < 400 && str_starts_with(strtolower($location), 'https://');

        return $redirects
            ? self::item('https', 'ok', 'origin_net_https_redirect')
            : self::item('https', 'warn', 'origin_net_no_https_redirect', ['status' => $response->getStatusCode()]);
    }

    /** @return array{key: string, status: string, text: string} */
    private function www(string $host): array
    {
        $other = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.' . $host;

        try {
            $ok = ($this->resolves)($other);
        } catch (\Throwable) {
            $ok = false;
        }

        return $ok
            ? self::item('www', 'ok', 'origin_net_www_ok', ['host' => $other])
            : self::item('www', 'warn', 'origin_net_www_missing', ['host' => $other]);
    }

    /** Anonymous, no redirects followed, short timeouts: the doctor must not hang the page. */
    private function http(): Guzzle
    {
        $handler = $this->handler;

        if ($handler === null) {
            try {
                $container = Container::getInstance();

                if ($container->bound(self::HANDLER)) {
                    $handler = $container->make(self::HANDLER);
                }
            } catch (\Throwable) {
            }
        }

        $options = [
            'http_errors' => false,
            'allow_redirects' => false,
            'connect_timeout' => 5,
            'timeout' => 10,
            'headers' => ['User-Agent' => 'aCloudflare doctor (Evolution CMS)', 'Accept' => 'text/html'],
        ];

        if ($this->pinned !== null && defined('CURLOPT_RESOLVE')) {
            [$host, $ip, $port] = $this->pinned;
            $ip = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
            // cURL matches host and port: the site URL's port, and 80 for the plain-http check.
            $options['curl'] = [CURLOPT_RESOLVE => array_map(static fn (int $p): string => $host . ':' . $p . ':' . $ip, array_values(array_unique([$port, 80])))];
        }

        if (is_callable($handler)) {
            $options['handler'] = HandlerStack::create($handler);
        }

        return new Guzzle($options);
    }

    /** @return array<string, mixed> */
    private function server(): array
    {
        return $this->server ?? $_SERVER;
    }

    private function console(): bool
    {
        return $this->console ?? UrlBuilder::inConsole();
    }

    /**
     * `snippet`: the `cloudflare:server` kind (Origin\Snippets) that addresses the finding.
     *
     * @return array{key: string, status: string, text: string, snippet?: string}
     */
    private static function item(string $key, string $status, string $text, array $replace = [], ?string $snippet = null): array
    {
        $item = ['key' => $key, 'status' => $status, 'text' => Lang::get($text, $replace)];

        return $snippet !== null ? $item + ['snippet' => $snippet] : $item;
    }
}
