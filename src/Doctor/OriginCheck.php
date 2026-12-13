<?php

namespace Elcreator\aCloudflare\Doctor;

use Closure;
use Elcreator\aCloudflare\Images\Quota;
use Elcreator\aCloudflare\Origin\CertificateCheck;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Security\Turnstile;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\EdgeRanges;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\WhatSiteSees;
use Elcreator\aCloudflare\Zones\ZoneMap;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\HandlerStack;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * How the origin and the CMS look from Cloudflare's side.
 *
 * `local()` reads only this process (no network): the site URL CLI workers build purges with,
 * FrankenPHP worker mode, whether the real visitor IP is on and visible, login throttling, and
 * which core additions would retire a workaround. `network()` fetches the site through the edge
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

    /** The trusted-proxies support proposed as core addition #1 (name not final: UNVERIFIED). */
    public const CORE_PROXIES = 'EvolutionCMS\Support\TrustedProxies';

    /** Core addition number => event that shows it landed (registered in system_eventnames). */
    public const CORE_EVENTS = [
        2 => 'OnManagerLoginFailed',
        4 => 'OnCacheCleared',
        5 => 'OnDocUrlChanged',
        6 => 'OnDocSort',
        7 => 'OnWebPageHeaders',
    ];

    /** @var Closure(string): bool */
    private Closure $resolves;

    /** @var callable|null a Guzzle handler for the site fetches */
    private $handler;

    /**
     * @param array<string, mixed>|null $server `$_SERVER` of the request (tests pass their own)
     * @param (Closure(string): bool)|null $resolves whether a host name has an address
     */
    public function __construct(
        private ?array $server = null,
        ?callable $handler = null,
        ?Closure $resolves = null,
        private ?bool $console = null,
    ) {
        $this->handler = $handler;
        $this->resolves = $resolves ?? static fn (string $host): bool => @gethostbynamel($host) !== false
            || (function_exists('dns_get_record') && !empty(@dns_get_record($host, DNS_CNAME | DNS_AAAA)));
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
        $items[] = $this->throttle($site);

        if (($captcha = self::captcha()) !== null) {
            $items[] = $captcha;
        }

        return [...$items, ...$this->core()];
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
     * @return list<array{key: string, status: string, text: string}>
     */
    public static function images(): array
    {
        $mode = Config::imagesTransformations();
        $items = [];

        if ($mode !== 'auto') {
            $items[] = self::item('images', 'info', $mode === 'on' ? 'images_mode_on' : 'images_mode_off');
        } else {
            $state = ZoneDoctor::state();

            foreach (ZoneMap::make()->zoneIds() as $zone) {
                $value = $state[$zone][ZoneDoctor::IMAGES_SETTING] ?? null;
                $items[] = match (true) {
                    in_array($value, ['on', 'open'], true) => self::item('images:' . $zone, 'ok', 'images_zone_on', ['zone' => $zone]),
                    !isset($state[$zone]) => self::item('images:' . $zone, 'unknown', 'images_zone_unknown', ['zone' => $zone]),
                    // A checked zone whose settings list had no such id (the id is unverified): no advice to enable.
                    $value === null => self::item('images:' . $zone, 'unknown', 'images_zone_unreported', ['zone' => $zone]),
                    default => self::item('images:' . $zone, 'info', 'images_zone_off', ['zone' => $zone, 'value' => $value]),
                };
            }
        }

        $quota = Quota::estimate();
        $items[] = self::item('images_quota', $quota['images'] === 0 ? 'info' : $quota['status'], 'images_quota', [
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
     * Throttling per IP is right only once the IP is the visitor's: before that every visitor
     * shares a handful of Cloudflare addresses and locks the others out.
     *
     * @param array<string, mixed>|null $site
     */
    private function throttle(?array $site): array
    {
        $on = self::throttleOn();

        if ($site === null) {
            return self::item('throttle', 'info', $on ? 'origin_throttle_on' : 'origin_throttle_wait');
        }

        $visible = ($site['enabled'] && $site['applied']) || $site['upstream'];

        return match (true) {
            $on && $visible => self::item('throttle', 'ok', 'origin_throttle_on'),
            $on && $site['peer_is_cloudflare'] => self::item('throttle', 'bad', 'origin_throttle_shared'),
            $on => self::item('throttle', 'ok', 'origin_throttle_on'),
            $visible => self::item('throttle', 'warn', 'origin_throttle_suggest'),
            default => self::item('throttle', 'info', 'origin_throttle_wait'),
        };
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

    /**
     * Each workaround with the core addition that would retire it, by feature detection: no
     * version numbers are promised for additions that have not landed.
     *
     * @return list<array{key: string, status: string, text: string}>
     */
    private function core(): array
    {
        $version = self::coreVersion();
        $events = [];

        try {
            $events = DB::table('system_eventnames')->whereIn('name', array_values(self::CORE_EVENTS))->pluck('name')->all();
        } catch (\Throwable) {
            // No table: every event counts as missing.
        }

        $present = [1 => class_exists(self::CORE_PROXIES) || defined('EVO_TRUSTED_PROXIES')];

        foreach (self::CORE_EVENTS as $number => $event) {
            $present[$number] = in_array($event, $events, true);
        }

        ksort($present);
        $items = [];

        foreach ($present as $number => $has) {
            $replace = ['core' => $version, 'feature' => Lang::get(sprintf('origin_core_feature_%d', $number))];
            $items[] = $has
                ? self::item('core_' . $number, 'ok', 'origin_core_has', $replace)
                : self::item('core_' . $number, 'info', 'origin_core_missing', $replace + ['without' => Lang::get(sprintf('origin_core_without_%d', $number))]);
        }

        return $items;
    }

    private static function coreVersion(): string
    {
        try {
            return self::coreLabel(function_exists('evo') ? (array) evo()->getVersionData() : []);
        } catch (\Throwable) {
            return self::coreLabel([]);
        }
    }

    /**
     * The installed core named as the manager's top menu names it: a release shows its number; a
     * site on a branch (make:site records `ref` and `commit`) shows the branch and short commit,
     * because the number in its version file belongs to the next release.
     *
     * @param array<string, mixed> $data evo()->getVersionData() without an argument
     */
    public static function coreLabel(array $data): string
    {
        $branch = is_string($data['branch'] ?? null) && $data['branch'] !== '' ? $data['branch'] : 'Evolution CMS';
        $ref = is_string($data['ref'] ?? null) ? $data['ref'] : '';
        $commit = is_string($data['commit'] ?? null) ? $data['commit'] : '';
        $version = is_string($data['version'] ?? null) && $data['version'] !== '' ? $data['version'] : '?';

        return $branch . ' ' . ($ref !== '' && preg_match('/^[0-9a-f]{40}$/D', $commit) ? $ref . ' @' . substr($commit, 0, 7) : $version);
    }

    /** @return list<array{key: string, status: string, text: string}> */
    private function fetchHome(string $url): array
    {
        try {
            $response = $this->http()->request('GET', $url);
        } catch (\Throwable $e) {
            return [self::item('fetch', 'bad', 'origin_net_failed', ['url' => $url, 'error' => mb_substr($e->getMessage(), 0, 200)])];
        }

        $items = [];
        $status = $response->getStatusCode();

        $items[] = $response->hasHeader('cf-ray')
            ? self::item('proxied', 'ok', 'origin_net_proxied', ['status' => $status, 'cache' => $response->getHeaderLine('cf-cache-status') ?: '-'])
            : self::item('proxied', 'warn', 'origin_net_not_proxied', ['status' => $status]);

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
