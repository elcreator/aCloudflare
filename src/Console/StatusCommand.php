<?php

namespace Elcreator\aCloudflare\Console;

use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Queue\Dispatcher;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `cloudflare:status`: token, zone map, queue and the latest purges. Calls the API only with
 * `--check` (otherwise the cached token check is shown).
 */
class StatusCommand extends Command
{
    protected $signature = 'cloudflare:status
        {--check : Verify the token and probe its permissions now}
        {--limit=10 : How many recent purges to list}';

    protected $description = 'Show the Cloudflare connection, zone map, queue and recent purges';

    public function handle(): int
    {
        $tokens = $this->laravel->bound(TokenStore::class) ? $this->laravel->make(TokenStore::class) : new TokenStore();
        $zones = $this->laravel->bound(ZoneMap::class) ? $this->laravel->make(ZoneMap::class) : new ZoneMap();

        $this->line('Token: ' . ($tokens->has() ? $tokens->masked() . ' (' . $tokens->source() . ')' : Lang::get('cli_no_token')));

        $check = $this->option('check') ? (new TokenCheck($tokens, $zones))->run() : (new TokenCheck($tokens, $zones))->cached();

        if ($check === null) {
            $this->line('Token check: ' . Lang::get('cli_check_not_cached'));
        } else {
            $features = array_keys(array_filter((array) ($check['features'] ?? [])));
            $this->line('Token check: ' . ($check['status'] ?: 'unknown') . ($check['error'] ? ' - ' . $check['error'] : ''));
            $this->line('Features: ' . ($features !== [] ? implode(', ', $features) : '-'));
        }

        $this->newLine();
        $this->line('Zones (' . $zones->file() . '):');
        $this->table(['site', 'hosts', 'zone'], array_map(
            static fn ($e) => [$e['key'], implode(', ', $e['hosts']), $e['zone_id'] !== '' ? $e['zone_id'] : '-'],
            $zones->entries()
        ));

        $queue = Dispatcher::status();
        $this->line('Queue: ' . ($queue['driver'] ?? '-') . ($queue['error'] ? ' - ' . $queue['error'] : ''));
        $this->line('Query string variants of a changed page: ' . (Config::purgeQueryVariants() ? 'purged by prefix' : 'not purged (exact URLs)')
            . ' (purge.query_variants ' . var_export(Config::get('purge.query_variants', 'auto'), true)
            . (function_exists('evo') ? ', Evo cache_type ' . (string) evo()->getConfig('cache_type', '1') : '') . ')');

        $this->newLine();
        $rows = DB::table(Purger::TABLE)->orderByDesc('id')->limit(max(1, (int) $this->option('limit')))->get();

        if ($rows->isEmpty()) {
            $this->line(Lang::get('cli_no_purges'));

            return self::SUCCESS;
        }

        $this->table(['#', 'at', 'host', 'reason', 'what', 'status', 'note'], $rows->map(static fn ($r) => [
            $r->id,
            (string) $r->created_at,
            $r->host,
            $r->reason,
            $r->everything ? 'everything' : count((array) json_decode((string) $r->urls, true)) . ' URL(s)'
                . (($p = count((array) json_decode((string) ($r->prefixes ?? ''), true))) > 0 ? ', ' . $p . ' prefix(es)' : ''),
            $r->status,
            (string) $r->cf_error,
        ])->all());

        return self::SUCCESS;
    }
}
