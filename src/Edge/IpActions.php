<?php

namespace Elcreator\aCloudflare\Edge;

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\EdgeEnvironment;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * IP Access Rules the site places at the edge, one per mapped zone, journalled in
 * `acf_ip_actions`. The single choke point: the binding, the queued job, the expiry and (later)
 * the manager all go through here, so the {@see Policy} guard cannot be skipped.
 *
 * Cloudflare rules do not expire on their own: `expires_at` is tracked here and `cloudflare:expire`
 * deletes what is due. A row is written before the rule is created, so a rule never exists
 * without a row to expire it. A rule this package did not create is never adopted or deleted.
 */
class IpActions
{
    public const TABLE = 'acf_ip_actions';

    public const EVENT = 'aCloudflare.IpActioned';

    /** Sources that are not a person: their rules always carry an expiry and ThreatCleared lifts them. */
    public const AUTOMATIC = ['aAnalytics', 'contract'];

    /** Contract mode => Cloudflare mode. */
    public const MODES = ['block' => 'block', 'challenge' => 'managed_challenge'];

    /** Prefix of the rule notes on Cloudflare, so the dashboard shows whose rule it is. */
    public const NOTE_PREFIX = '[aCloudflare] ';

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        private ?Client $client = null,
        private ?ZoneMap $zones = null,
        private ?Policy $policy = null,
        private ?TokenStore $tokens = null,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): int => time();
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
            // A default instance below.
        }

        return new self();
    }

    public function policy(): Policy
    {
        if ($this->policy !== null) {
            return $this->policy;
        }

        try {
            $container = Container::getInstance();

            if ($container->bound(Policy::class)) {
                return $this->policy = $container->make(Policy::class);
            }
        } catch (\Throwable) {
        }

        return $this->policy = new Policy();
    }

    /** A token and at least one zone: the minimum for any rule. */
    public function configured(): bool
    {
        return ($this->tokens ??= new TokenStore())->has() && $this->zones()->zoneIds() !== [];
    }

    /**
     * Block or challenge one address on every mapped zone.
     *
     * @param string $mode block | challenge
     * @param int|null $ttl seconds; null is "no expiry" for a person, the default TTL otherwise
     * @return array{ok: bool, reason?: string, rules: int}
     */
    public function place(string $ip, string $mode, string $note, ?int $ttl, string $source): array
    {
        $ip = EdgeEnvironment::ip($ip) ?? '';

        if (!isset(self::MODES[$mode])) {
            return ['ok' => false, 'reason' => 'mode', 'rules' => 0];
        }

        $refusal = $this->policy()->refusal($ip);

        if ($refusal !== null) {
            self::log(2, 'IP action on ' . $ip . ' refused: ' . $refusal);

            return ['ok' => false, 'reason' => $refusal, 'rules' => 0];
        }

        if (!$this->configured()) {
            return ['ok' => false, 'reason' => 'unconfigured', 'rules' => 0];
        }

        $ttl = $this->ttl($ttl, $source);
        $now = ($this->now)();
        $expires = $ttl !== null ? date('Y-m-d H:i:s', $now + $ttl) : null;
        $note = mb_substr(trim($note), 0, 400);
        $cfNotes = mb_substr(self::NOTE_PREFIX . ($note !== '' ? $note . ' ' : '') . '(' . $source
            . ($expires !== null ? ', until ' . gmdate('Y-m-d H:i', $now + $ttl) . ' UTC' : '') . ')', 0, 500);
        $placed = 0;

        foreach ($this->zones()->zoneIds() as $zone) {
            $placed += $this->placeInZone($zone, $ip, $mode, $note, $cfNotes, $source, $expires, $now) ? 1 : 0;
        }

        if ($placed === 0) {
            return ['ok' => false, 'reason' => 'api', 'rules' => 0];
        }

        Purger::dispatch(self::EVENT, ['ip' => $ip, 'mode' => $mode, 'ttl' => $ttl, 'note' => $note, 'source' => $source]);

        return ['ok' => true, 'rules' => $placed];
    }

    /**
     * Delete the rules this package placed for an address (only those of `$sources` when given).
     *
     * @param list<string>|null $sources
     * @return bool true when none of those rules is left active
     */
    public function lift(string $ip, ?array $sources = null, string $by = 'unblock'): bool
    {
        $ip = EdgeEnvironment::ip($ip) ?? trim($ip);
        $query = DB::table(self::TABLE)->where('ip', $ip)->whereNull('lifted_at');

        if ($sources !== null) {
            $query->whereIn('source', $sources);
        }

        $rows = $query->get()->all();
        $lifted = 0;

        foreach ($rows as $row) {
            $lifted += $this->liftRow($row) ? 1 : 0;
        }

        if ($lifted > 0) {
            Purger::dispatch(self::EVENT, ['ip' => $ip, 'mode' => 'unblock', 'ttl' => null, 'note' => '', 'source' => $by]);
        }

        return $lifted === count($rows);
    }

    /**
     * Lift every rule whose expiry has passed. A transient failure stays for the next run.
     *
     * @return array{lifted: int, failed: int}
     */
    public function expire(): array
    {
        $rows = DB::table(self::TABLE)
            ->whereNull('lifted_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', date('Y-m-d H:i:s', ($this->now)()))
            ->orderBy('id')
            ->get()
            ->all();

        $lifted = [];
        $failed = 0;

        foreach ($rows as $row) {
            if ($this->liftRow($row)) {
                $lifted[$row->ip] = true;
            } else {
                $failed++;
            }
        }

        foreach (array_keys($lifted) as $ip) {
            Purger::dispatch(self::EVENT, ['ip' => (string) $ip, 'mode' => 'unblock', 'ttl' => null, 'note' => '', 'source' => 'expire']);
        }

        return ['lifted' => count($rows) - $failed, 'failed' => $failed];
    }

    /** Active rows for an address, newest first. */
    public function active(string $ip, ?array $sources = null): array
    {
        $query = DB::table(self::TABLE)->where('ip', EdgeEnvironment::ip($ip) ?? trim($ip))->whereNull('lifted_at');

        if ($sources !== null) {
            $query->whereIn('source', $sources);
        }

        return $query->orderByDesc('id')->get()->all();
    }

    /** A person may place a permanent rule; anything automatic gets the default, all capped. */
    private function ttl(?int $ttl, string $source): ?int
    {
        $automatic = in_array($source, self::AUTOMATIC, true);

        if ($ttl === null || $ttl <= 0) {
            return $automatic ? Config::defaultTtl() : null;
        }

        return $automatic ? min(Config::maxTtl(), max(60, $ttl)) : max(60, $ttl);
    }

    private function placeInZone(string $zone, string $ip, string $mode, string $note, string $cfNotes, string $source, ?string $expires, int $now): bool
    {
        $stamp = date('Y-m-d H:i:s', $now);
        $existing = DB::table(self::TABLE)->where('ip', $ip)->where('zone_id', $zone)->whereNull('lifted_at')
            ->whereNotNull('cf_rule_id')->orderByDesc('id')->first();

        if ($existing !== null) {
            // An automatic request never weakens or shortens what a person placed.
            if (in_array($source, self::AUTOMATIC, true) && !in_array((string) $existing->source, self::AUTOMATIC, true)) {
                return true;
            }

            try {
                $this->client()->patch('zones/' . $zone . '/firewall/access_rules/rules/' . $existing->cf_rule_id, [
                    'mode' => self::MODES[$mode],
                    'notes' => $cfNotes,
                ]);
            } catch (ApiException) {
                return false;
            }

            DB::table(self::TABLE)->where('id', $existing->id)->update([
                'mode' => $mode, 'note' => $note, 'source' => $source, 'expires_at' => $expires, 'updated_at' => $stamp,
            ]);

            return true;
        }

        $id = DB::table(self::TABLE)->insertGetId([
            'ip' => $ip, 'zone_id' => $zone, 'mode' => $mode, 'note' => $note, 'source' => $source,
            'expires_at' => $expires, 'created_at' => $stamp, 'updated_at' => $stamp,
        ]);

        try {
            $result = $this->client()->post('zones/' . $zone . '/firewall/access_rules/rules', [
                'mode' => self::MODES[$mode],
                'configuration' => ['target' => str_contains($ip, ':') ? 'ip6' : 'ip', 'value' => $ip],
                'notes' => $cfNotes,
            ])->result;
        } catch (ApiException) {
            // No rule was created (or Cloudflare has its own rule for it, which is not ours to track).
            DB::table(self::TABLE)->where('id', $id)->delete();

            return false;
        }

        $ruleId = is_array($result) ? (string) ($result['id'] ?? '') : '';

        DB::table(self::TABLE)->where('id', $id)->update(['cf_rule_id' => $ruleId !== '' ? $ruleId : null]);

        return true;
    }

    private function liftRow(object $row): bool
    {
        $ruleId = (string) ($row->cf_rule_id ?? '');
        $zone = (string) ($row->zone_id ?? '');

        if ($ruleId !== '' && $zone !== '') {
            try {
                $this->client()->delete('zones/' . $zone . '/firewall/access_rules/rules/' . $ruleId);
            } catch (ApiException $e) {
                // Already gone at Cloudflare (deleted by hand): lifted as far as we are concerned.
                if ($e->httpStatus !== 404) {
                    return false;
                }
            }
        }

        DB::table(self::TABLE)->where('id', $row->id)->update([
            'lifted_at' => date('Y-m-d H:i:s', ($this->now)()),
            'updated_at' => date('Y-m-d H:i:s', ($this->now)()),
        ]);

        return true;
    }

    private function client(): Client
    {
        return $this->client ??= Client::make($this->tokens);
    }

    private function zones(): ZoneMap
    {
        return $this->zones ??= new ZoneMap();
    }

    private static function log(int $type, string $message): void
    {
        try {
            if (function_exists('evo')) {
                evo()->logEvent(0, $type, $message, Client::LOG_SOURCE);
            }
        } catch (\Throwable) {
        }
    }
}
