<?php

namespace Elcreator\aCloudflare\Security;

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;
use InvalidArgumentException;

/**
 * Security switches with an explanation and a warning each: Bot Fight Mode, blocking AI bots,
 * Hotlink Protection and Email Obfuscation.
 *
 * `read()` only GETs and stores a snapshot in acf_state `security_toggles` (with the current
 * security level for the panic card); the page renders from it and never calls Cloudflare.
 * `set()` changes one switch on a click. An auth refusal marks the item read-only until the
 * next read, as the settings doctor does.
 */
class Toggles
{
    public const STATE = 'security_toggles';

    /**
     * key => endpoint under `zones/<id>/`, the field, its on/off values. Bot Fight Mode and AI
     * bots live on the bot management config (PUT, Free fields), the others are zone settings
     * (PATCH `{value}`). Endpoints, field names and the permission bot management needs are
     * UNVERIFIED against a live zone.
     */
    public const TOGGLES = [
        'bot_fight_mode' => ['path' => 'bot_management', 'field' => 'fight_mode', 'on' => true, 'off' => false],
        'ai_bots' => ['path' => 'bot_management', 'field' => 'ai_bots_protection', 'on' => 'block', 'off' => 'disabled'],
        'hotlink_protection' => ['path' => 'settings/hotlink_protection', 'field' => 'value', 'on' => 'on', 'off' => 'off'],
        'email_obfuscation' => ['path' => 'settings/email_obfuscation', 'field' => 'value', 'on' => 'on', 'off' => 'off'],
    ];

    /** Title, explanation, warning (literal keys, so the lang test sees them). */
    public const TEXTS = [
        'bot_fight_mode' => ['toggle_bot_fight_mode', 'toggle_bot_fight_mode_why', 'toggle_bot_fight_mode_warn'],
        'ai_bots' => ['toggle_ai_bots', 'toggle_ai_bots_why', 'toggle_ai_bots_warn'],
        'hotlink_protection' => ['toggle_hotlink_protection', 'toggle_hotlink_protection_why', 'toggle_hotlink_protection_warn'],
        'email_obfuscation' => ['toggle_email_obfuscation', 'toggle_email_obfuscation_why', 'toggle_email_obfuscation_warn'],
    ];

    /** Bot management fields a Free zone has; a PUT carries them all so none is reset. */
    private const BOT_FIELDS = ['fight_mode', 'ai_bots_protection', 'enable_js'];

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
     * Read the switches and the security level of every mapped zone (or one). GETs only.
     *
     * @return array<string, array<string, mixed>> zone id => snapshot
     */
    public function read(?string $zone = null): array
    {
        $state = $zone === null ? [] : self::state();

        foreach ($this->zones()->zoneIds() as $id) {
            if ($zone === null || $zone === $id) {
                $state[$id] = $this->readZone($id);
            }
        }

        State::put(self::STATE, ['zones' => $state]);

        return $state;
    }

    /**
     * Turn one switch on or off.
     *
     * @return array{zone: string, key: string, status: string, on?: bool|null, error?: string}
     *     status: set | read_only | failed
     * @throws InvalidArgumentException on an unknown key or zone
     */
    public function set(string $zone, string $key, bool $on): array
    {
        if (!isset(self::TOGGLES[$key])) {
            throw new InvalidArgumentException('key');
        }

        if (!in_array($zone, $this->zones()->zoneIds(), true)) {
            throw new InvalidArgumentException('zone');
        }

        $toggle = self::TOGGLES[$key];
        $value = $on ? $toggle['on'] : $toggle['off'];
        $result = ['zone' => $zone, 'key' => $key];
        $state = self::state();
        $snapshot = is_array($state[$zone] ?? null) ? $state[$zone] : ['checked_at' => null, 'error' => null, 'items' => [], 'bots' => [], 'security_level' => null];

        try {
            if ($toggle['path'] === 'bot_management') {
                // Every Free field, so a PUT that replaces the config resets nothing.
                $bots = is_array($snapshot['bots'] ?? null) && $snapshot['bots'] !== [] ? $snapshot['bots'] : $this->bots($zone);
                $answer = $this->client()->put('zones/' . $zone . '/bot_management', [$toggle['field'] => $value] + $bots)->result;
                $snapshot['bots'] = is_array($answer) ? array_intersect_key($answer, array_flip(self::BOT_FIELDS)) : $bots;
                $read = is_array($answer) && array_key_exists($toggle['field'], $answer) ? $answer[$toggle['field']] : $value;
            } else {
                $answer = $this->client()->patch('zones/' . $zone . '/' . $toggle['path'], ['value' => $value])->result;
                $read = is_array($answer) && array_key_exists('value', $answer) ? $answer['value'] : $value;
            }
        } catch (ApiException $e) {
            if ($e->isAuthError()) {
                $snapshot['items'][$key] = ['on' => $snapshot['items'][$key]['on'] ?? null, 'read_only' => true];
                $state[$zone] = $snapshot;
                State::put(self::STATE, ['zones' => $state]);

                return $result + ['status' => 'read_only', 'error' => $e->getMessage()];
            }

            return $result + ['status' => 'failed', 'error' => $e->getMessage()];
        }

        $now = self::isOn($key, $read);
        $snapshot['items'][$key] = ['on' => $now, 'read_only' => false];
        $state[$zone] = $snapshot;
        State::put(self::STATE, ['zones' => $state]);

        return $result + ['status' => $now === $on ? 'set' : 'failed', 'on' => $now];
    }

    /**
     * The snapshot per zone with texts, as the page shows it.
     *
     * @return list<array<string, mixed>>
     */
    public static function report(): array
    {
        $zones = [];

        foreach (self::state() as $id => $snapshot) {
            $items = [];
            // Snapshots read before refusals became read-only rows kept "10000 Authentication error" as the error.
            $legacyRefusal = self::onlyRefusals($snapshot['error'] ?? null);

            foreach (self::TOGGLES as $key => $toggle) {
                $item = is_array($snapshot['items'][$key] ?? null) ? $snapshot['items'][$key] : ['on' => null, 'read_only' => false];

                if ($legacyRefusal && $item['on'] === null) {
                    $item['read_only'] = true;
                }

                $items[] = $item + [
                    'key' => $key,
                    'title' => Lang::get(self::TEXTS[$key][0]),
                    'why' => Lang::get(self::TEXTS[$key][1]),
                    'warn' => Lang::get(self::TEXTS[$key][2]),
                ];
            }

            $zones[] = [
                'zone' => (string) $id,
                'checked_at' => $snapshot['checked_at'] ?? null,
                'error' => $legacyRefusal ? null : ($snapshot['error'] ?? null),
                'security_level' => $snapshot['security_level'] ?? null,
                'items' => $items,
            ];
        }

        return $zones;
    }

    /** Whether a stored error text names only permission refusals ("10000 Authentication error ..."). */
    private static function onlyRefusals(mixed $error): bool
    {
        if (!is_string($error) || $error === '' || !preg_match_all('/(?:^|\s|;\s)(\d{3,5}) /', $error, $m)) {
            return false;
        }

        $refusals = array_diff(ApiException::AUTH_CODES, ApiException::BAD_TOKEN_CODES);

        return array_diff(array_map('intval', $m[1]), $refusals) === [];
    }

    /** @return array<string, array<string, mixed>> */
    public static function state(): array
    {
        $state = State::get(self::STATE);

        return is_array($state['zones'] ?? null) ? array_filter($state['zones'], 'is_array') : [];
    }

    /** Whether a value read from Cloudflare means "on" (null: not known). */
    public static function isOn(string $key, mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        $toggle = self::TOGGLES[$key];

        if ($value === $toggle['on'] || (is_string($value) && is_string($toggle['on']) && strtolower($value) === $toggle['on'])) {
            return true;
        }

        // AI bots: anything but "disabled" (e.g. only_on_ad_pages) still blocks some.
        return $key === 'ai_bots' ? (is_string($value) && strtolower($value) !== 'disabled') : false;
    }

    /** @return array<string, mixed> */
    private function readZone(string $zone): array
    {
        $snapshot = ['checked_at' => date(DATE_ATOM), 'error' => null, 'items' => [], 'bots' => [], 'security_level' => null];
        $errors = [];

        // A read refused for lack of a permission: the switch cannot be set either (the page asks for the row).
        foreach (['hotlink_protection', 'email_obfuscation', 'security_level'] as $setting) {
            $refused = false;

            try {
                $answer = $this->client()->get('zones/' . $zone . '/settings/' . $setting, [], false)->result;
                $value = is_array($answer) ? ($answer['value'] ?? null) : null;
            } catch (ApiException $e) {
                $value = null;
                $refused = $e->isPermissionRefusal();

                // A missing permission is the row's read-only state with its link, not an error text.
                if (!$refused) {
                    $errors[$e->getMessage()] = true;
                }
            }

            if ($setting === 'security_level') {
                $snapshot['security_level'] = $value !== null ? (string) $value : null;
            } else {
                $snapshot['items'][$setting] = ['on' => self::isOn($setting, $value), 'read_only' => $refused];
            }
        }

        $botsRefused = false;

        try {
            $snapshot['bots'] = $this->bots($zone);
        } catch (ApiException $e) {
            $botsRefused = $e->isPermissionRefusal();

            if (!$botsRefused) {
                $errors[$e->getMessage()] = true;
            }
        }

        foreach (['bot_fight_mode', 'ai_bots'] as $key) {
            $field = self::TOGGLES[$key]['field'];
            $snapshot['items'][$key] = ['on' => $botsRefused ? null : self::isOn($key, $snapshot['bots'][$field] ?? null), 'read_only' => $botsRefused];
        }

        $snapshot['error'] = $errors !== [] ? implode(' ', array_keys($errors)) : null;

        return $snapshot;
    }

    /**
     * @return array<string, mixed> the Free bot management fields
     * @throws ApiException
     */
    private function bots(string $zone): array
    {
        $answer = $this->client()->get('zones/' . $zone . '/bot_management', [], false)->result;

        return is_array($answer) ? array_intersect_key($answer, array_flip(self::BOT_FIELDS)) : [];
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
