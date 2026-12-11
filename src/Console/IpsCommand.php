<?php

namespace Elcreator\aCloudflare\Console;

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Support\EdgeRanges;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\Lang;
use Illuminate\Console\Command;

/**
 * `cloudflare:ips`: refresh the cached Cloudflare edge ranges from `GET /ips` (no token needed).
 * Scheduled daily; a failed refresh keeps the previous list (or the bundled one).
 */
class IpsCommand extends Command
{
    public const NAME = 'cloudflare:ips';

    protected $signature = 'cloudflare:ips';

    protected $description = 'Refresh the cached Cloudflare IP ranges used to trust CF-Connecting-IP';

    public function handle(): int
    {
        try {
            $data = EdgeRanges::refresh();
        } catch (\Throwable $e) {
            $message = Lang::get('cli_ips_failed', ['error' => $e->getMessage()]);

            // ApiException is already in the event log (Client logs it).
            if (!$e instanceof ApiException && function_exists('evo')) {
                try {
                    evo()->logEvent(0, 3, $message, Client::LOG_SOURCE);
                } catch (\Throwable) {
                }
            }

            $this->error($message);

            return self::FAILURE;
        }

        $this->info(Lang::get('cli_ips_updated', [
            'v4' => count($data['ipv4']),
            'v6' => count($data['ipv6']),
            'file' => EdgeSettings::rangesFile(),
        ]));

        return self::SUCCESS;
    }
}
