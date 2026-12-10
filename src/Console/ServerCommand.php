<?php

namespace Elcreator\aCloudflare\Console;

use Elcreator\aCloudflare\Origin\Snippets;
use Elcreator\aCloudflare\Support\Lang;
use Illuminate\Console\Command;

/**
 * `cloudflare:server`: print server configuration for an origin behind Cloudflare (nginx
 * real_ip + catch-all, Apache mod_remoteip, firewall rules with a refresh script and systemd
 * timer, Authenticated Origin Pulls). Prints only: nothing is written or applied.
 */
class ServerCommand extends Command
{
    public const NAME = 'cloudflare:server';

    protected $signature = 'cloudflare:server
        {--nginx : nginx real_ip list and a default_server that rejects unknown names}
        {--apache : Apache mod_remoteip config}
        {--firewall=off : nftables (also when given without a value) | ufw | iptables: rules, refresh script, systemd timer}
        {--aop : Authenticated Origin Pulls for nginx}';

    protected $description = 'Print web-server and firewall config for an origin behind Cloudflare (never applied)';

    public function handle(): int
    {
        $parts = [];

        if ($this->option('nginx')) {
            $parts[] = Snippets::render('nginx');
        }

        if ($this->option('apache')) {
            $parts[] = Snippets::render('apache');
        }

        // Absent: the default `off`; given without a value: null.
        $firewall = $this->option('firewall');

        if ($firewall !== 'off') {
            $firewall = strtolower(trim((string) $firewall));
            $firewall = $firewall === '' ? 'nftables' : $firewall;

            if (!in_array($firewall, Snippets::FIREWALLS, true)) {
                $this->error(Lang::get('cli_server_firewall', ['allowed' => implode(', ', Snippets::FIREWALLS)]));

                return self::FAILURE;
            }

            $parts[] = Snippets::render('firewall', $firewall);
        }

        if ($this->option('aop')) {
            $parts[] = Snippets::render('aop');
        }

        if ($parts === []) {
            $this->line(Lang::get('cli_server_usage'));

            return self::FAILURE;
        }

        $this->line(implode("\n", $parts));

        return self::SUCCESS;
    }
}
