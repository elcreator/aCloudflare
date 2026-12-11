<?php

namespace Elcreator\aCloudflare\Security;

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;

/**
 * The panic button: the zone security level raised to "I'm Under Attack" (or High) for a number
 * of hours, then put back by itself.
 *
 * Cloudflare does not revert a security level, so the level found before is kept in acf_state
 * `panic` (`{zones: {<id>: {previous, level, until, since, by}}}`) and `cloudflare:expire` (every
 * five minutes) calls {@see revertDue()}. A second press only changes the level and the end time:
 * `previous` stays the level from before the first press. A revert first reads the level: when a
 * person changed it in the meantime, theirs is kept and the entry dropped. A failed revert stays
 * for the next run.
 */
class Panic
{
    public const STATE = 'panic';

    /** Zone setting path (UNVERIFIED id against a live zone; values off..under_attack). */
    public const SETTING = 'settings/security_level';

    public const LEVELS = ['under_attack', 'high'];

    public const EVENT = 'aCloudflare.UnderAttack';

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(
        private ?Client $client = null,
        private ?ZoneMap $zones = null,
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
        }

        return new self();
    }

    /**
     * Raise the level on every mapped zone (or one) until now + `$hours`.
     *
     * @return list<array{zone: string, status: string, previous?: string, until?: string, error?: string}>
     *     status: engaged | extended | read_only | failed
     */
    public function engage(string $level, int $hours, ?string $zone = null, string $by = 'manager'): array
    {
        if (!in_array($level, self::LEVELS, true)) {
            throw new \InvalidArgumentException('level');
        }

        $now = ($this->now)();
        $until = $now + max(1, $hours) * 3600;
        $results = [];

        foreach ($this->targets($zone) as $id) {
            $entry = self::state()[$id] ?? null;
            $result = ['zone' => $id];

            try {
                $previous = is_array($entry) ? (string) $entry['previous'] : $this->current($id);
                // An answer without a value: revert to Cloudflare's default level.
                $previous = $previous !== '' ? $previous : 'medium';
                $this->client()->patch('zones/' . $id . '/' . self::SETTING, ['value' => $level]);
            } catch (ApiException $e) {
                $results[] = $result + ['status' => $e->isAuthError() ? 'read_only' : 'failed', 'error' => $e->getMessage()];
                continue;
            }

            $this->put($id, [
                'previous' => $previous,
                'level' => $level,
                'until' => $until,
                'since' => is_array($entry) ? (int) $entry['since'] : $now,
                'by' => $by,
                'error' => null,
            ]);
            Purger::dispatch(self::EVENT, ['zone' => $id, 'on' => true, 'level' => $level, 'until' => gmdate(DATE_ATOM, $until), 'by' => $by]);
            $results[] = $result + ['status' => is_array($entry) ? 'extended' : 'engaged', 'previous' => $previous, 'until' => gmdate(DATE_ATOM, $until)];
        }

        return $results;
    }

    /**
     * Put the level back now on every zone in panic (or one).
     *
     * @return list<array{zone: string, status: string, error?: string}>
     *     status: released | changed (a person set another level; kept) | failed | read_only
     */
    public function release(?string $zone = null, string $by = 'manager'): array
    {
        $results = [];

        foreach (self::state() as $id => $entry) {
            if ($zone === null || $zone === (string) $id) {
                $results[] = $this->revert((string) $id, $entry, $by);
            }
        }

        return $results;
    }

    /**
     * Revert every zone whose time is up (called by `cloudflare:expire`).
     *
     * @return array{released: int, failed: int}
     */
    public function revertDue(): array
    {
        $now = ($this->now)();
        $released = 0;
        $failed = 0;

        foreach (self::state() as $id => $entry) {
            if ((int) ($entry['until'] ?? 0) > $now) {
                continue;
            }

            $status = $this->revert((string) $id, $entry, 'expire')['status'];
            in_array($status, ['released', 'changed'], true) ? $released++ : $failed++;
        }

        return ['released' => $released, 'failed' => $failed];
    }

    /** @return array<string, array<string, mixed>> zone id => panic entry */
    public static function state(): array
    {
        $state = State::get(self::STATE);
        $zones = is_array($state['zones'] ?? null) ? $state['zones'] : [];

        return array_filter($zones, static fn ($e) => is_array($e) && isset($e['previous'], $e['level']));
    }

    /** @return array{zone: string, status: string, error?: string} */
    private function revert(string $zone, array $entry, string $by): array
    {
        try {
            $current = $this->current($zone);

            if ($current === (string) $entry['level']) {
                $this->client()->patch('zones/' . $zone . '/' . self::SETTING, ['value' => (string) $entry['previous']]);
                $status = 'released';
            } else {
                $status = 'changed';
            }
        } catch (ApiException $e) {
            $entry['error'] = $e->getMessage();
            $this->put($zone, $entry);

            return ['zone' => $zone, 'status' => $e->isAuthError() ? 'read_only' : 'failed', 'error' => $e->getMessage()];
        }

        $this->put($zone, null);
        Purger::dispatch(self::EVENT, ['zone' => $zone, 'on' => false, 'level' => $status === 'released' ? (string) $entry['previous'] : $current, 'until' => null, 'by' => $by]);

        return ['zone' => $zone, 'status' => $status];
    }

    /** @throws ApiException */
    private function current(string $zone): string
    {
        $answer = $this->client()->get('zones/' . $zone . '/' . self::SETTING)->result;

        return is_array($answer) ? (string) ($answer['value'] ?? '') : '';
    }

    /** @return list<string> */
    private function targets(?string $zone): array
    {
        $ids = $this->zones()->zoneIds();

        return $zone === null ? $ids : array_values(array_intersect($ids, [$zone]));
    }

    private function put(string $zone, ?array $entry): void
    {
        $state = State::get(self::STATE);
        $state = is_array($state) ? $state : [];
        $zones = is_array($state['zones'] ?? null) ? $state['zones'] : [];

        if ($entry === null) {
            unset($zones[$zone]);
        } else {
            $zones[$zone] = $entry;
        }

        State::put(self::STATE, ['zones' => $zones]);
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
