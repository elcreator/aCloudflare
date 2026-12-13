<?php

namespace Elcreator\aCloudflare\Support;

/**
 * The "show what the site sees" check for the settings page: who connected, what Cloudflare said
 * about the visitor, and the IP and scheme the site ended up with. When the override is off (or
 * did not run), `would_be` shows what it would produce.
 */
final class WhatSiteSees
{
    /** @return array<string, mixed> */
    public static function current(): array
    {
        return self::report($_SERVER, EdgeRanges::load(), EdgeSettings::enabled()) + [
            'ranges_source' => EdgeRanges::source(),
            'ranges_updated' => EdgeRanges::data()['updated'],
        ];
    }

    /**
     * @param array<string, mixed> $server
     * @param list<string> $ranges
     * @return array{enabled: bool, applied: bool, peer: string, peer_is_cloudflare: bool, upstream: bool, header: string,
     *     visitor_scheme: string, ip: string, scheme: string, would_be: array{ip: string, scheme: string},
     *     worker_mode: bool}
     */
    public static function report(array $server, array $ranges, bool $enabled): array
    {
        $applied = isset($server[EdgeEnvironment::PEER]);
        $peer = (string) ($applied ? $server[EdgeEnvironment::PEER] : ($server['REMOTE_ADDR'] ?? ''));
        $preview = $applied ? $server : EdgeEnvironment::apply($server, $ranges);
        $peerIsCloudflare = EdgeEnvironment::inRanges($peer, $ranges);
        $header = (string) ($server['HTTP_CF_CONNECTING_IP'] ?? '');

        return [
            'enabled' => $enabled,
            'applied' => $applied,
            'peer' => $peer,
            'peer_is_cloudflare' => $peerIsCloudflare,
            // nginx real_ip (or another proxy) already put the visitor in REMOTE_ADDR: the peer is
            // the visitor, so "not Cloudflare" does not mean the request bypassed Cloudflare.
            'upstream' => !$applied && !$peerIsCloudflare && $header !== '' && $header === (string) ($server['REMOTE_ADDR'] ?? ''),
            'header' => $header,
            'visitor_scheme' => (string) EdgeEnvironment::visitorScheme($server),
            'ip' => (string) ($server['REMOTE_ADDR'] ?? ''),
            'scheme' => EdgeEnvironment::scheme($server),
            'would_be' => [
                'ip' => (string) ($preview['REMOTE_ADDR'] ?? ''),
                'scheme' => EdgeEnvironment::scheme($preview),
            ],
            'worker_mode' => EdgeEnvironment::workerMode($server),
        ];
    }
}
