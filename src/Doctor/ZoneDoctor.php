<?php

namespace Elcreator\aCloudflare\Doctor;

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;
use InvalidArgumentException;

/**
 * Compares each mapped zone's settings with the recommendations and fixes one on request.
 *
 * `run()` only reads (GET); nothing is changed without an explicit `fix()` (a click or a CLI
 * flag). A click sets the recommended value; a person may also pick another one, but only one of
 * {@see OPTIONS}, so a request can never send an arbitrary value to Cloudflare.
 *
 * Whether the token may edit settings cannot be read up front (the token check probes with a
 * GET, which proves Read only, and Cloudflare has no endpoint listing a token's own policies), so
 * an auth refusal of a PATCH marks the zone read-only until the next run; the report then offers
 * no fix buttons. The report lives in acf_state `settings_doctor`; the page renders only from it.
 */
class ZoneDoctor
{
    public const STATE = 'settings_doctor';

    /**
     * Zone setting that says whether Image Transformations (Image Resizing) serve /cdn-cgi/image
     * (on | open | off). Read from the same settings list, stored as `image_resizing` in the zone
     * report for `Images\CfImage`; not a recommendation. Id UNVERIFIED against a live zone.
     */
    public const IMAGES_SETTING = 'image_resizing';

    /**
     * key => setting path under `zones/<id>/`, the values that pass, the fix value. Setting ids,
     * value spellings and the Tiered Cache endpoint are from Cloudflare's API docs as remembered
     * at implementation time: UNVERIFIED against a live zone. `ssl` is judged in {@see evaluate()}.
     */
    public const RECOMMENDATIONS = [
        'ssl' => ['path' => 'settings/ssl', 'ok' => ['strict'], 'fix' => 'strict'],
        'always_use_https' => ['path' => 'settings/always_use_https', 'ok' => ['on'], 'fix' => 'on'],
        'min_tls_version' => ['path' => 'settings/min_tls_version', 'ok' => ['1.2', '1.3'], 'fix' => '1.2'],
        'tls_1_3' => ['path' => 'settings/tls_1_3', 'ok' => ['on', 'zrt'], 'fix' => 'on'],
        'http3' => ['path' => 'settings/http3', 'ok' => ['on'], 'fix' => 'on'],
        '0rtt' => ['path' => 'settings/0rtt', 'ok' => ['on'], 'fix' => 'on'],
        'early_hints' => ['path' => 'settings/early_hints', 'ok' => ['on'], 'fix' => 'on'],
        'brotli' => ['path' => 'settings/brotli', 'ok' => ['on'], 'fix' => 'on'],
        'tiered_cache' => ['path' => 'cache/tiered_cache_smart_topology_enable', 'ok' => ['on'], 'fix' => 'on'],
        'always_online' => ['path' => 'settings/always_online', 'ok' => ['on'], 'fix' => 'on'],
        // 0 = "Respect existing headers".
        'browser_cache_ttl' => ['path' => 'settings/browser_cache_ttl', 'ok' => [0], 'fix' => 0],
        'rocket_loader' => ['path' => 'settings/rocket_loader', 'ok' => ['off'], 'fix' => 'off'],
    ];

    /**
     * Values a person may choose for each setting (the recommendation stays one of them), so a
     * setting can be changed back or to another value after a fix. Browser Cache TTL lists the
     * values Cloudflare's API accepts (seconds, 0 = "Respect existing headers"); a plan that
     * refuses one answers with an error shown as is. Lists UNVERIFIED against a live zone.
     */
    public const OPTIONS = [
        'ssl' => ['off', 'flexible', 'full', 'strict'],
        'always_use_https' => ['on', 'off'],
        'min_tls_version' => ['1.0', '1.1', '1.2', '1.3'],
        'tls_1_3' => ['on', 'off', 'zrt'],
        'http3' => ['on', 'off'],
        '0rtt' => ['on', 'off'],
        'early_hints' => ['on', 'off'],
        'brotli' => ['on', 'off'],
        'tiered_cache' => ['on', 'off'],
        'always_online' => ['on', 'off'],
        'browser_cache_ttl' => [0, 30, 60, 120, 300, 1200, 1800, 3600, 7200, 10800, 14400, 18000, 28800, 43200, 57600, 72000,
            86400, 172800, 259200, 345600, 432000, 691200, 1382400, 2073600, 2678400, 5356800, 16070400, 31536000],
        'rocket_loader' => ['on', 'off'],
    ];

    /** Title and explanation of each recommendation (literal keys, so the lang test sees them). */
    public const TEXTS = [
        'ssl' => ['doctor_ssl', 'doctor_ssl_why'],
        'always_use_https' => ['doctor_always_use_https', 'doctor_always_use_https_why'],
        'min_tls_version' => ['doctor_min_tls_version', 'doctor_min_tls_version_why'],
        'tls_1_3' => ['doctor_tls_1_3', 'doctor_tls_1_3_why'],
        'http3' => ['doctor_http3', 'doctor_http3_why'],
        '0rtt' => ['doctor_0rtt', 'doctor_0rtt_why'],
        'early_hints' => ['doctor_early_hints', 'doctor_early_hints_why'],
        'brotli' => ['doctor_brotli', 'doctor_brotli_why'],
        'tiered_cache' => ['doctor_tiered_cache', 'doctor_tiered_cache_why'],
        'always_online' => ['doctor_always_online', 'doctor_always_online_why'],
        'browser_cache_ttl' => ['doctor_browser_cache_ttl', 'doctor_browser_cache_ttl_why'],
        'rocket_loader' => ['doctor_rocket_loader', 'doctor_rocket_loader_why'],
    ];

    public function __construct(
        private ?Client $client = null,
        private ?ZoneMap $zones = null,
        private ?TokenStore $tokens = null,
    ) {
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

    /**
     * Read the settings of every mapped zone (or one) and store the report. GETs only.
     *
     * @return array<string, array<string, mixed>> zone id => zone report
     */
    public function run(?string $zone = null): array
    {
        // A full run forgets zones no longer mapped (their fixes would be refused).
        $state = $zone === null ? [] : self::state();

        foreach ($this->zones()->zoneIds() as $id) {
            if ($zone !== null && $zone !== $id) {
                continue;
            }

            $state[$id] = $this->readZone($id);
        }

        State::put(self::STATE, ['zones' => $state]);

        return $state;
    }

    /**
     * Set the recommended value, or `$value` when given (one of {@see OPTIONS}). The zone must be
     * mapped and checked.
     *
     * @return array{zone: string, key: string, status: string, item?: array<string, mixed>, error?: string}
     *     status: fixed | unchanged (already that value) | read_only | unavailable | failed
     * @throws InvalidArgumentException on an unknown key/zone/value or a zone never checked
     */
    public function fix(string $zone, string $key, mixed $value = null): array
    {
        if (!isset(self::RECOMMENDATIONS[$key])) {
            throw new InvalidArgumentException('key');
        }

        $chosen = $value === null ? null : self::option($key, $value);

        if ($value !== null && $chosen === null) {
            throw new InvalidArgumentException('value');
        }

        if (!in_array($zone, $this->zones()->zoneIds(), true)) {
            throw new InvalidArgumentException('zone');
        }

        $state = self::state();
        $report = $state[$zone] ?? null;
        $item = is_array($report) ? ($report['items'][$key] ?? null) : null;

        if (!is_array($item)) {
            throw new InvalidArgumentException('unchecked');
        }

        $result = ['zone' => $zone, 'key' => $key];

        if (($report['can_edit'] ?? null) === false) {
            return $result + ['status' => 'read_only', 'item' => $item];
        }

        if ($item['status'] === 'unavailable') {
            return $result + ['status' => 'unavailable', 'item' => $item];
        }

        if ($chosen === null ? $item['status'] === 'ok' : (string) $item['value'] === (string) $chosen) {
            return $result + ['status' => 'unchanged', 'item' => $item];
        }

        if ($chosen === null && $item['fix'] === null) {
            return $result + ['status' => 'unavailable', 'item' => $item];
        }

        $sent = $chosen ?? $item['fix'];

        try {
            $answer = $this->client()->patch('zones/' . $zone . '/' . self::RECOMMENDATIONS[$key]['path'], ['value' => $sent])->result;
        } catch (ApiException $e) {
            // A known auth code (or a bare 401/403): a 403 with another code may be a plan limit of this one setting.
            if ($e->isAuthError() && ($e->getCode() === 0 || in_array($e->getCode(), ApiException::AUTH_CODES, true))) {
                $report['can_edit'] = false;
                $state[$zone] = $report;
                State::put(self::STATE, ['zones' => $state]);

                return $result + ['status' => 'read_only', 'item' => $item];
            }

            return $result + ['status' => 'failed', 'item' => $item, 'error' => $e->getMessage()];
        }

        // From the PATCH answer: a re-read could race, and the fake API forgets between calls.
        $value = is_array($answer) && array_key_exists('value', $answer) ? $answer['value'] : $sent;
        $editable = !is_array($answer) || ($answer['editable'] ?? true) !== false;
        $item = self::evaluate($key, $value, $editable);
        $report['items'][$key] = $item;
        $report['can_edit'] = true;
        $state[$zone] = $report;
        State::put(self::STATE, ['zones' => $state]);

        // Judged by the value sent: SSL may still offer a next step (Full -> Strict).
        return $result + ['status' => (string) $value === (string) $sent ? 'fixed' : 'failed', 'item' => $item];
    }

    /**
     * The stored report, per zone, with texts and whether each item offers a fix button.
     *
     * @return list<array<string, mixed>>
     */
    public static function report(bool $mayManage = true): array
    {
        $zones = [];

        foreach (self::state() as $id => $report) {
            if (!is_array($report)) {
                continue;
            }

            $readOnly = ($report['can_edit'] ?? null) === false;
            $items = [];

            foreach (self::RECOMMENDATIONS as $key => $row) {
                $item = $report['items'][$key] ?? null;

                if (!is_array($item)) {
                    continue;
                }

                $settable = $mayManage && !$readOnly && $item['status'] !== 'unavailable';
                $items[] = $item + [
                    'key' => $key,
                    'title' => Lang::get(self::TEXTS[$key][0]),
                    'why' => Lang::get(self::TEXTS[$key][1]),
                    'value_label' => self::label($key, $item['value']),
                    'fix_label' => self::label($key, $item['fix']),
                    'fixable' => $settable && $item['status'] !== 'ok' && $item['fix'] !== null,
                    // value => label; the page offers them only to someone who may change the setting.
                    'options' => $settable
                        ? array_combine(array_map('strval', self::OPTIONS[$key]), array_map(static fn ($o) => self::label($key, $o), self::OPTIONS[$key]))
                        : [],
                ];
            }

            $zones[] = [
                'zone' => (string) $id,
                'checked_at' => $report['checked_at'] ?? null,
                'error' => $report['error'] ?? null,
                'read_only' => $readOnly,
                'items' => $items,
                'problems' => count(array_filter($items, static fn ($i) => in_array($i['status'], ['warn', 'bad'], true))),
            ];
        }

        return $zones;
    }

    /** The allowed value matching `$value` (typed as Cloudflare expects it), or null. */
    public static function option(string $key, mixed $value): mixed
    {
        if (!is_scalar($value)) {
            return null;
        }

        foreach (self::OPTIONS[$key] ?? [] as $option) {
            if ((string) $option === trim((string) $value)) {
                return $option;
            }
        }

        return null;
    }

    /** How a value reads on the page: Browser Cache TTL in time units, other values as Cloudflare spells them. */
    public static function label(string $key, mixed $value): string
    {
        if (!is_scalar($value)) {
            return '-';
        }

        if ($key !== 'browser_cache_ttl' || !is_numeric($value)) {
            return (string) $value;
        }

        $seconds = (int) $value;

        foreach ([[86400, 'doctor_ttl_days'], [3600, 'doctor_ttl_hours'], [60, 'doctor_ttl_minutes']] as [$unit, $text]) {
            if ($seconds >= $unit && $seconds % $unit === 0) {
                return Lang::get($text, ['n' => intdiv($seconds, $unit)]);
            }
        }

        return $seconds === 0 ? Lang::get('doctor_ttl_respect') : Lang::get('doctor_ttl_seconds', ['n' => $seconds]);
    }

    /** @return array<string, array<string, mixed>> */
    public static function state(): array
    {
        $state = State::get(self::STATE);

        return is_array($state['zones'] ?? null) ? $state['zones'] : [];
    }

    /**
     * Judge one value. `fix` is the value a click would set (null: nothing to do).
     *
     * @return array{value: mixed, editable: bool, status: string, fix: mixed}
     */
    public static function evaluate(string $key, mixed $value, bool $editable = true): array
    {
        $row = self::RECOMMENDATIONS[$key];

        if ($value === null) {
            return ['value' => null, 'editable' => false, 'status' => 'unavailable', 'fix' => null];
        }

        if ($key === 'ssl') {
            // Flexible/off -> Full first: Strict needs a valid origin certificate, and a click
            // must not take the site down with 526 errors. Full -> Strict is the next step.
            [$status, $fix] = match ((string) $value) {
                'strict', 'origin_pull' => ['ok', null],
                'full' => ['warn', 'strict'],
                default => ['bad', 'full'],
            };
        } elseif ($key === 'browser_cache_ttl') {
            $ok = is_numeric($value) && (int) $value === 0;
            [$status, $fix] = $ok ? ['ok', null] : ['warn', $row['fix']];
        } else {
            $ok = in_array((string) $value, array_map('strval', $row['ok']), true);
            [$status, $fix] = $ok ? ['ok', null] : ['warn', $row['fix']];
        }

        if (!$editable && $status !== 'ok') {
            // The plan or Cloudflare fixes this value: worth knowing, nothing to click.
            return ['value' => $value, 'editable' => false, 'status' => 'unavailable', 'fix' => null];
        }

        return ['value' => $value, 'editable' => $editable, 'status' => $status, 'fix' => $fix];
    }

    /** @return array<string, mixed> */
    private function readZone(string $zone): array
    {
        $report = ['checked_at' => date(DATE_ATOM), 'error' => null, 'can_edit' => null, 'items' => []];

        try {
            $list = $this->client()->get('zones/' . $zone . '/settings')->result;
        } catch (ApiException $e) {
            $report['error'] = $e->isAuthError() ? Lang::get('doctor_no_read') : $e->getMessage();

            return $report;
        }

        $settings = [];

        foreach (is_array($list) ? $list : [] as $setting) {
            if (is_array($setting) && isset($setting['id'])) {
                $settings[(string) $setting['id']] = $setting;
            }
        }

        $report[self::IMAGES_SETTING] = isset($settings[self::IMAGES_SETTING]['value']) && is_scalar($settings[self::IMAGES_SETTING]['value'])
            ? (string) $settings[self::IMAGES_SETTING]['value']
            : null;

        foreach (self::RECOMMENDATIONS as $key => $row) {
            $setting = null;

            if (str_starts_with($row['path'], 'settings/')) {
                $setting = $settings[substr($row['path'], 9)] ?? null;
            } else {
                try {
                    $answer = $this->client()->get('zones/' . $zone . '/' . $row['path'], [], false)->result;
                    $setting = is_array($answer) ? $answer : null;
                } catch (ApiException) {
                    // Not offered for this zone or this token: reported as unavailable.
                }
            }

            $report['items'][$key] = self::evaluate(
                $key,
                is_array($setting) && array_key_exists('value', $setting) ? $setting['value'] : null,
                !is_array($setting) || ($setting['editable'] ?? true) !== false,
            );
        }

        return $report;
    }

    private function client(): Client
    {
        return $this->client ??= Client::make($this->tokens);
    }

    private function zones(): ZoneMap
    {
        return $this->zones ??= new ZoneMap();
    }
}
