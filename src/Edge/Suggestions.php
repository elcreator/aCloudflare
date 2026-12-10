<?php

namespace Elcreator\aCloudflare\Edge;

use Elcreator\aCloudflare\Support\State;

/**
 * Edge actions proposed by aAnalytics and not taken (no auto-respond), for the Security tab.
 * One entry per address in `acf_state`, newest first, capped.
 */
final class Suggestions
{
    public const STATE_KEY = 'ip_suggestions';

    public const MAX = 100;

    /** @param array<string, mixed> $threat normalised ThreatDetected payload */
    public static function add(array $threat, int $now): void
    {
        $list = self::raw();
        $ip = (string) $threat['ip'];
        $count = (int) ($list[$ip]['count'] ?? 0) + 1;
        unset($list[$ip]);

        $list = [$ip => [
            'ip' => $ip,
            'mode' => (string) $threat['mode'],
            'score' => $threat['score'],
            'kinds' => $threat['kinds'],
            'ttl' => $threat['ttl'],
            'note' => (string) $threat['note'],
            'count' => $count,
            'at' => gmdate(DATE_ATOM, $now),
        ]] + $list;

        State::put(self::STATE_KEY, array_slice($list, 0, self::MAX, true));
    }

    public static function forget(string $ip): void
    {
        $list = self::raw();

        if (isset($list[$ip])) {
            unset($list[$ip]);
            State::put(self::STATE_KEY, $list);
        }
    }

    /**
     * The suggestions with what aAnalytics knows about each address now (`actor`, null without it).
     *
     * @return list<array<string, mixed>>
     */
    public static function list(): array
    {
        $out = [];

        foreach (self::raw() as $item) {
            $item['actor'] = Signals::actorScore((string) $item['ip']);
            $out[] = $item;
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private static function raw(): array
    {
        $list = State::get(self::STATE_KEY, []);

        return is_array($list) ? array_filter($list, static fn ($i) => is_array($i) && isset($i['ip'])) : [];
    }
}
