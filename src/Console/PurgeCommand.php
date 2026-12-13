<?php

namespace Elcreator\aCloudflare\Console;

use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\Lang;
use Illuminate\Console\Command;

/**
 * `cloudflare:purge`: purge URLs, documents or everything now, ignoring the merge window.
 */
class PurgeCommand extends Command
{
    protected $signature = 'cloudflare:purge
        {--url=* : URL or path to purge (repeatable)}
        {--prefix=* : URL or path to purge with every deeper path and query string (repeatable)}
        {--doc=* : Document id whose URL to purge (repeatable)}
        {--all : Purge Everything in every mapped zone (or in the zone of --host)}
        {--host= : Host that paths and --all refer to (multisite)}';

    protected $description = 'Purge Cloudflare cache by URL, by document or everything';

    public function handle(): int
    {
        $urls = array_values(array_filter(array_map('trim', (array) $this->option('url'))));
        $prefixes = array_values(array_filter(array_map('trim', (array) $this->option('prefix'))));
        $docs = array_values(array_filter(array_map('intval', (array) $this->option('doc'))));
        $all = (bool) $this->option('all');
        $host = trim((string) $this->option('host')) ?: null;

        if ((int) ($urls !== [] || $prefixes !== []) + (int) ($docs !== []) + (int) $all !== 1) {
            $this->error(Lang::get('cli_purge_usage'));

            return self::INVALID;
        }

        $requests = [];

        if ($all) {
            $requests[] = ['reason' => 'cli', 'host' => $host, 'everything' => true];
        } elseif ($urls !== [] || $prefixes !== []) {
            $requests[] = ['reason' => 'cli', 'host' => $host, 'urls' => $urls, 'prefixes' => $prefixes];
        } else {
            $builder = new UrlBuilder();

            foreach ($docs as $id) {
                $url = $builder->forDocument($id);

                if ($url === null) {
                    $this->error(Lang::get('cli_doc_no_url', ['id' => $id]));

                    return self::FAILURE;
                }

                $requests[] = ['reason' => 'cli', 'document_id' => $id, 'urls' => [$url]];
            }
        }

        $outcomes = $this->laravel->make(Purger::class)->purge($requests, true);

        if ($outcomes === []) {
            $this->error(Lang::get('cli_nothing_purged'));

            return self::FAILURE;
        }

        $this->table(
            ['#', 'zone', 'host', 'what', 'status', 'note'],
            array_map(static fn ($o) => [
                $o['id'],
                $o['zone'],
                $o['host'],
                $o['everything'] ? 'everything' : $o['urls'] . ' URL(s)' . ($o['prefixes'] > 0 ? ', ' . $o['prefixes'] . ' prefix(es)' : ''),
                $o['status'],
                (string) $o['error'],
            ], $outcomes)
        );

        $failed = array_filter($outcomes, static fn ($o) => $o['status'] === 'failed');

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
