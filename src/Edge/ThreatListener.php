<?php

namespace Elcreator\aCloudflare\Edge;

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Queue\Dispatcher;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\EdgeEnvironment;
use Elcreator\aCloudflare\Support\State;
use Illuminate\Contracts\Events\Dispatcher as Events;

/**
 * aAnalytics' string-named threat events. They may fire on a front-end request, so nothing here
 * calls Cloudflare: an allowed action is queued (`ip_action`), anything else becomes a suggestion.
 *
 *   aAnalytics.ThreatDetected  {ip, subnet, score, kinds[], evidence[], recommended: observe|challenge|block, ttl}
 *   aAnalytics.ThreatCleared   {ip}
 *
 * Payloads are accepted wrapped (`dispatch($name, [$payload])`) or spread by Laravel when sent bare.
 */
final class ThreatListener
{
    public const DETECTED = 'aAnalytics.ThreatDetected';

    public const CLEARED = 'aAnalytics.ThreatCleared';

    public const SOURCE = 'aAnalytics';

    /** acf_state: ip => when aAnalytics last cleared it, so a place still queued then is dropped. */
    public const CLEARED_STATE = 'ip_cleared';

    /** Cleared marks older than this are pruned (a queued place never waits that long). */
    private const CLEARED_KEEP = 86400;

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(?\Closure $now = null)
    {
        $this->now = $now ?? static fn (): int => time();
    }

    public function register(Events $events): void
    {
        $events->listen(self::DETECTED, [$this, 'onThreatDetected']);
        $events->listen(self::CLEARED, [$this, 'onThreatCleared']);
    }

    public function onThreatDetected(mixed ...$args): void
    {
        try {
            $threat = self::normalise(self::payload($args));

            if ($threat === null) {
                return;
            }

            // Cheap checks only (no DNS on a front-end request); the job runs the whole guard.
            if (IpActions::make()->policy()->refusal($threat['ip'], false) !== null) {
                return;
            }

            $auto = Config::autoRespond();

            if ($auto === 'off') {
                Suggestions::add($threat, ($this->now)());

                return;
            }

            $mode = $auto === 'challenge' ? 'challenge' : $threat['mode'];

            Dispatcher::push(IpActionJob::NAME, [
                'action' => 'place',
                'ip' => $threat['ip'],
                'mode' => $mode,
                'note' => $threat['note'],
                'ttl' => $threat['ttl'],
                'source' => self::SOURCE,
                'at' => ($this->now)(),
            ], IpActionJob::key('place', $threat['ip']));
        } catch (\Throwable $e) {
            self::log(self::DETECTED . ': ' . $e->getMessage());
        }
    }

    public function onThreatCleared(mixed ...$args): void
    {
        try {
            $ip = EdgeEnvironment::ip((string) (self::payload($args)['ip'] ?? ''));

            if ($ip === null) {
                return;
            }

            Suggestions::forget($ip);
            self::markCleared($ip, ($this->now)());

            if (IpActions::make()->active($ip, [self::SOURCE]) === []) {
                return;
            }

            Dispatcher::push(IpActionJob::NAME, ['action' => 'lift', 'ip' => $ip, 'sources' => [self::SOURCE], 'by' => self::SOURCE], IpActionJob::key('lift', $ip));
        } catch (\Throwable $e) {
            self::log(self::CLEARED . ': ' . $e->getMessage());
        }
    }

    /** Whether aAnalytics cleared the address at or after `$at`. */
    public static function clearedSince(string $ip, int $at): bool
    {
        $marks = State::get(self::CLEARED_STATE, []);

        return is_array($marks) && isset($marks[$ip]) && (int) $marks[$ip] >= $at;
    }

    private static function markCleared(string $ip, int $now): void
    {
        $marks = State::get(self::CLEARED_STATE, []);
        $marks = array_filter(is_array($marks) ? $marks : [], static fn ($t) => (int) $t > $now - self::CLEARED_KEEP);
        $marks[$ip] = $now;
        State::put(self::CLEARED_STATE, $marks);
    }

    /**
     * @param list<mixed> $args
     * @return array<string, mixed>
     */
    private static function payload(array $args): array
    {
        if (isset($args[0]) && is_array($args[0])) {
            return $args[0];
        }

        // A bare `{ip: ...}` spread by Laravel arrives as its values, the ip first.
        return isset($args[0]) && is_string($args[0]) ? ['ip' => $args[0]] : [];
    }

    /**
     * The threat as this package uses it, or null when there is nothing to act on.
     *
     * @param array<string, mixed> $payload
     * @return array{ip: string, mode: string, score: mixed, kinds: list<string>, ttl: int|null, note: string}|null
     */
    public static function normalise(array $payload): ?array
    {
        $ip = EdgeEnvironment::ip((string) ($payload['ip'] ?? ''));
        $mode = strtolower(trim((string) ($payload['recommended'] ?? '')));

        // `observe` never acts, and is not worth a suggestion either.
        if ($ip === null || !isset(IpActions::MODES[$mode])) {
            return null;
        }

        $kinds = array_values(array_filter(array_map(
            static fn ($k) => is_scalar($k) ? mb_substr((string) $k, 0, 40) : '',
            is_array($payload['kinds'] ?? null) ? $payload['kinds'] : []
        )));
        $score = $payload['score'] ?? null;
        $ttl = isset($payload['ttl']) && is_numeric($payload['ttl']) && (int) $payload['ttl'] > 0 ? (int) $payload['ttl'] : null;
        $note = 'aAnalytics' . ($kinds !== [] ? ': ' . implode(', ', array_slice($kinds, 0, 5)) : '')
            . (is_numeric($score) ? ' (score ' . $score . ')' : '');

        return [
            'ip' => $ip,
            'mode' => $mode,
            'score' => is_numeric($score) ? $score + 0 : null,
            'kinds' => $kinds,
            'ttl' => $ttl,
            'note' => $note,
        ];
    }

    private static function log(string $message): void
    {
        try {
            if (function_exists('evo')) {
                evo()->logEvent(0, 2, $message, Client::LOG_SOURCE);
            }
        } catch (\Throwable) {
        }
    }
}
