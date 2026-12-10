<?php

namespace Elcreator\aCloudflare\Origin;

use Elcreator\aCloudflare\Support\EdgeRanges;
use InvalidArgumentException;

/**
 * Server configuration for an origin behind Cloudflare, generated as text and never applied:
 * the PHP user must not have root. The same idea as aMount's `Services\ServerConfig` (small
 * fragments with a header saying where they go), minus the writing.
 *
 * Everything is optional: the package's PHP-level real-IP override already gives the right IP
 * and scheme. These add correct addresses in web-server logs and protection PHP cannot give
 * (firewall, TLS handshake for unknown names, Authenticated Origin Pulls).
 *
 * Rules carry the ranges known now ({@see EdgeRanges::data()}); the firewall refresh script
 * fetches them itself from Cloudflare when it runs as root and never reads a file the PHP user
 * could write.
 */
final class Snippets
{
    public const KINDS = ['nginx', 'apache', 'firewall', 'aop'];

    public const FIREWALLS = ['nftables', 'ufw', 'iptables'];

    public const SCRIPT_PATH = '/usr/local/sbin/acloudflare-firewall-refresh';

    public const AOP_CA_URL = 'https://developers.cloudflare.com/ssl/static/authenticated_origin_pull_ca.pem';

    /**
     * @param array{ipv4: list<string>, ipv6: list<string>, updated?: string}|null $ranges
     */
    public static function render(string $kind, ?string $firewall = null, ?array $ranges = null): string
    {
        $ranges ??= EdgeRanges::data();

        return match ($kind) {
            'nginx' => self::nginx($ranges),
            'apache' => self::apache($ranges),
            'firewall' => self::firewall($firewall ?? 'nftables', $ranges),
            'aop' => self::aop(),
            default => throw new InvalidArgumentException('kind'),
        };
    }

    /** real_ip from Cloudflare peers only, and a catch-all server that refuses unknown names. */
    public static function nginx(array $ranges): string
    {
        $out = "# aCloudflare: nginx behind Cloudflare. Generated " . self::stamp($ranges) . "; refresh with\n"
            . "#   php artisan cloudflare:server --nginx   (or set NGINX_REALIP_FILE in the firewall refresh script)\n"
            . "#\n"
            . "# 1) http {} level, e.g. /etc/nginx/conf.d/cloudflare-realip.conf:\n";

        foreach ([...$ranges['ipv4'], ...$ranges['ipv6']] as $cidr) {
            $out .= 'set_real_ip_from ' . $cidr . ";\n";
        }

        return $out . "real_ip_header CF-Connecting-IP;\n"
            . "\n"
            . "# 2) A default server answering names you do not serve (scanners hitting the bare IP).\n"
            . "#    ssl_reject_handshake needs nginx 1.19.4+; no certificate is needed for it.\n"
            . "server {\n"
            . "    listen 80 default_server;\n"
            . "    listen [::]:80 default_server;\n"
            . "    listen 443 ssl default_server;\n"
            . "    listen [::]:443 ssl default_server;\n"
            . "    server_name _;\n"
            . "    ssl_reject_handshake on;\n"
            . "    return 444;\n"
            . "}\n";
    }

    /** mod_remoteip: server or virtual-host config (RemoteIPTrustedProxy is not allowed in .htaccess). */
    public static function apache(array $ranges): string
    {
        $out = "# aCloudflare: Apache behind Cloudflare. Generated " . self::stamp($ranges) . ".\n"
            . "# Server or <VirtualHost> config, not .htaccess. Enable the module first: a2enmod remoteip\n"
            . "# Logs: use %a instead of %h in LogFormat to log the visitor address.\n"
            . "<IfModule mod_remoteip.c>\n"
            . "    RemoteIPHeader CF-Connecting-IP\n";

        foreach ([...$ranges['ipv4'], ...$ranges['ipv6']] as $cidr) {
            $out .= '    RemoteIPTrustedProxy ' . $cidr . "\n";
        }

        return $out . "</IfModule>\n";
    }

    /** Rules for 80/443 (Cloudflare and loopback only), the refresh script and its systemd timer. */
    public static function firewall(string $backend, array $ranges): string
    {
        if (!in_array($backend, self::FIREWALLS, true)) {
            throw new InvalidArgumentException('firewall');
        }

        $rules = match ($backend) {
            'nftables' => self::nftables($ranges),
            'ufw' => self::ufw($ranges),
            'iptables' => self::iptables($ranges),
        };

        return "# aCloudflare: firewall (" . $backend . ") allowing ports 80/443 only from Cloudflare and localhost.\n"
            . "# Generated " . self::stamp($ranges) . ". Nothing here is applied for you; run it as root.\n"
            . "# Keep another way in (SSH is not touched, other ports are not touched).\n"
            . "#\n"
            . "# ===== 1. Rules with the current ranges =====\n"
            . $rules
            . "\n# ===== 2. " . self::SCRIPT_PATH . " (install -m 700 -o root) =====\n"
            . self::script($backend)
            . "\n# ===== 3. systemd timer: daily refresh =====\n"
            . self::timer();
    }

    /** Authenticated Origin Pulls: only Cloudflare's client certificate may open a TLS session. */
    public static function aop(): string
    {
        return "# aCloudflare: Authenticated Origin Pulls (nginx).\n"
            . "# 1) curl -fsSo /etc/nginx/certs/cloudflare-origin-pull-ca.pem " . self::AOP_CA_URL . "\n"
            . "# 2) Add to the site's server { listen 443 ssl; ... } block:\n"
            . "ssl_client_certificate /etc/nginx/certs/cloudflare-origin-pull-ca.pem;\n"
            . "ssl_verify_client on;\n"
            . "# 3) nginx -t && systemctl reload nginx\n"
            . "# 4) Cloudflare dashboard: SSL/TLS > Origin Server > Authenticated Origin Pulls: On.\n"
            . "#    Turn it on in Cloudflare right after the reload: until then every request gets 400.\n";
    }

    private static function nftables(array $ranges): string
    {
        return "# /etc/nftables.d/acloudflare.nft, then: nft -f /etc/nftables.d/acloudflare.nft\n"
            . "# (include it from /etc/nftables.conf so it survives a reboot)\n"
            . "table inet acloudflare {}\n"
            . "delete table inet acloudflare\n"
            . "table inet acloudflare {\n"
            . "    set cf4 { type ipv4_addr; flags interval; elements = { " . implode(', ', $ranges['ipv4']) . " } }\n"
            . "    set cf6 { type ipv6_addr; flags interval; elements = { " . implode(', ', $ranges['ipv6']) . " } }\n"
            . "    chain input {\n"
            . "        type filter hook input priority -10; policy accept;\n"
            . "        iif \"lo\" accept\n"
            . "        tcp dport { 80, 443 } ip saddr @cf4 accept\n"
            . "        tcp dport { 80, 443 } ip6 saddr @cf6 accept\n"
            . "        tcp dport { 80, 443 } drop\n"
            . "    }\n"
            . "}\n";
    }

    private static function ufw(array $ranges): string
    {
        $out = "# Allows first, the deny last (ufw matches in order). Localhost is not filtered by ufw.\n";

        foreach ([...$ranges['ipv4'], ...$ranges['ipv6']] as $cidr) {
            $out .= "ufw allow proto tcp from " . $cidr . " to any port 80,443 comment 'acloudflare'\n";
        }

        return $out . "ufw deny proto tcp to any port 80,443 comment 'acloudflare'\n";
    }

    private static function iptables(array $ranges): string
    {
        $out = '';

        foreach (['iptables' => $ranges['ipv4'], 'ip6tables' => $ranges['ipv6']] as $tool => $list) {
            $out .= $tool . " -N acloudflare 2>/dev/null || " . $tool . " -F acloudflare\n"
                . $tool . " -A acloudflare -i lo -j RETURN\n";

            foreach ($list as $cidr) {
                $out .= $tool . " -A acloudflare -s " . $cidr . " -j RETURN\n";
            }

            $out .= $tool . " -A acloudflare -j DROP\n"
                . $tool . " -C INPUT -p tcp -m multiport --dports 80,443 -j acloudflare 2>/dev/null || "
                . $tool . " -I INPUT -p tcp -m multiport --dports 80,443 -j acloudflare\n";
        }

        return $out . "# Persist: netfilter-persistent save (Debian/Ubuntu) or your distribution's equivalent.\n";
    }

    /**
     * Runs as root: fetches the lists from Cloudflare, validates every line, refuses short lists
     * before touching any rule, and only ever handles ports 80/443.
     */
    public static function script(string $backend): string
    {
        $apply = match ($backend) {
            'nftables' => <<<'SH'
NFT_FILE="${NFT_FILE:-/etc/nftables.d/acloudflare.nft}"
apply_rules() {
    mkdir -p "$(dirname "$NFT_FILE")"
    local tmp="$NFT_FILE.new"
    {
        echo 'table inet acloudflare {}'
        echo 'delete table inet acloudflare'
        echo 'table inet acloudflare {'
        echo "    set cf4 { type ipv4_addr; flags interval; elements = { $(join_by ', ' "${V4[@]}") } }"
        echo "    set cf6 { type ipv6_addr; flags interval; elements = { $(join_by ', ' "${V6[@]}") } }"
        echo '    chain input {'
        echo '        type filter hook input priority -10; policy accept;'
        echo '        iif "lo" accept'
        echo '        tcp dport { 80, 443 } ip saddr @cf4 accept'
        echo '        tcp dport { 80, 443 } ip6 saddr @cf6 accept'
        echo '        tcp dport { 80, 443 } drop'
        echo '    }'
        echo '}'
    } > "$tmp"
    nft -c -f "$tmp" || { echo "nft rejected the new rules; kept the old ones" >&2; rm -f "$tmp"; exit 1; }
    mv "$tmp" "$NFT_FILE"
    nft -f "$NFT_FILE"
}
SH,
            'ufw' => <<<'SH'
# UNVERIFIED: relies on `ufw show added` printing rules with their comment.
apply_rules() {
    local rules
    rules="$({ ufw show added | grep "comment 'acloudflare'" || true; } | sed -e "s/^ufw //" -e "s/ comment 'acloudflare'//")"
    # The deny goes first: a failure halfway then leaves the ports open, never Cloudflare locked out.
    { printf '%s\n' "$rules" | grep '^deny ' || true; } | while read -r rule; do eval "ufw --force delete $rule" >/dev/null; done
    { printf '%s\n' "$rules" | grep -v '^deny ' | sed '/^$/d' || true; } | while read -r rule; do eval "ufw --force delete $rule" >/dev/null; done
    for cidr in "${V4[@]}" "${V6[@]}"; do
        ufw allow proto tcp from "$cidr" to any port 80,443 comment 'acloudflare' >/dev/null
    done
    ufw deny proto tcp to any port 80,443 comment 'acloudflare' >/dev/null
}
SH,
            'iptables' => <<<'SH'
apply_rules() {
    local tool cidr
    for tool in iptables ip6tables; do
        if [ "$tool" = iptables ]; then set -- "${V4[@]}"; else set -- "${V6[@]}"; fi
        "$tool" -N acloudflare 2>/dev/null || "$tool" -F acloudflare
        "$tool" -A acloudflare -i lo -j RETURN
        for cidr in "$@"; do "$tool" -A acloudflare -s "$cidr" -j RETURN; done
        "$tool" -A acloudflare -j DROP
        "$tool" -C INPUT -p tcp -m multiport --dports 80,443 -j acloudflare 2>/dev/null \
            || "$tool" -I INPUT -p tcp -m multiport --dports 80,443 -j acloudflare
    done
    command -v netfilter-persistent >/dev/null && netfilter-persistent save >/dev/null || true
}
SH,
            default => throw new InvalidArgumentException('firewall'),
        };

        $script = <<<'SH'
#!/usr/bin/env bash
# aCloudflare: refresh the Cloudflare ranges allowed on ports 80/443 (backend: __BACKEND__).
# Generated by `php artisan cloudflare:server --firewall=__BACKEND__`. Run as root.
set -euo pipefail

# Optional: also rewrite nginx's real_ip list (then nginx -t and reload; restored on failure).
NGINX_REALIP_FILE="${NGINX_REALIP_FILE:-}"

join_by() { local sep="$1"; shift; local out="$1"; shift; for item in "$@"; do out="$out$sep$item"; done; printf '%s' "$out"; }

fetch() {
    curl -fsS --max-time 20 "$1" | tr -d '\r' | sed '/^$/d'
}

mapfile -t V4 < <(fetch https://www.cloudflare.com/ips-v4)
mapfile -t V6 < <(fetch https://www.cloudflare.com/ips-v6)

for cidr in "${V4[@]}"; do
    [[ "$cidr" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}/([89]|[12][0-9]|3[0-2])$ ]] || { echo "bad IPv4 range: $cidr" >&2; exit 1; }
done
for cidr in "${V6[@]}"; do
    [[ "$cidr" =~ ^[0-9a-fA-F:]+/(1[6-9]|[2-9][0-9]|1[01][0-9]|12[0-8])$ ]] || { echo "bad IPv6 range: $cidr" >&2; exit 1; }
done
# An empty or truncated answer must never replace working rules.
if [ "${#V4[@]}" -lt 5 ] || [ "${#V6[@]}" -lt 2 ]; then
    echo "too few ranges (${#V4[@]} IPv4, ${#V6[@]} IPv6); rules unchanged" >&2
    exit 1
fi

__APPLY__

apply_rules

if [ -n "$NGINX_REALIP_FILE" ]; then
    [ -f "$NGINX_REALIP_FILE" ] && cp -p "$NGINX_REALIP_FILE" "$NGINX_REALIP_FILE.bak"
    { for cidr in "${V4[@]}" "${V6[@]}"; do echo "set_real_ip_from $cidr;"; done; echo "real_ip_header CF-Connecting-IP;"; } > "$NGINX_REALIP_FILE"
    if nginx -t >/dev/null 2>&1; then
        systemctl reload nginx
    else
        echo "nginx -t failed; previous real_ip file restored" >&2
        [ -f "$NGINX_REALIP_FILE.bak" ] && mv "$NGINX_REALIP_FILE.bak" "$NGINX_REALIP_FILE"
        exit 1
    fi
fi

echo "aCloudflare: ${#V4[@]} IPv4 and ${#V6[@]} IPv6 ranges applied (__BACKEND__)"

SH;

        return str_replace(['__BACKEND__', '__APPLY__'], [$backend, $apply], $script);
    }

    public static function timer(): string
    {
        return "# /etc/systemd/system/acloudflare-firewall.service\n"
            . "[Unit]\n"
            . "Description=Refresh Cloudflare ranges in the firewall (aCloudflare)\n"
            . "Wants=network-online.target\n"
            . "After=network-online.target\n"
            . "\n"
            . "[Service]\n"
            . "Type=oneshot\n"
            . "ExecStart=" . self::SCRIPT_PATH . "\n"
            . "\n"
            . "# /etc/systemd/system/acloudflare-firewall.timer\n"
            . "[Unit]\n"
            . "Description=Daily Cloudflare range refresh (aCloudflare)\n"
            . "\n"
            . "[Timer]\n"
            . "OnCalendar=daily\n"
            . "RandomizedDelaySec=1h\n"
            . "Persistent=true\n"
            . "\n"
            . "[Install]\n"
            . "WantedBy=timers.target\n"
            . "\n"
            . "# Then: systemctl daemon-reload && systemctl enable --now acloudflare-firewall.timer\n";
    }

    private static function stamp(array $ranges): string
    {
        $updated = trim((string) ($ranges['updated'] ?? ''));

        return date('Y-m-d') . ' from ' . count($ranges['ipv4']) . ' IPv4 / ' . count($ranges['ipv6']) . ' IPv6 ranges'
            . ($updated !== '' ? ' (list of ' . $updated . ')' : '');
    }
}
