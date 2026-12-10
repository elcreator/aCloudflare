<?php

namespace Elcreator\aCloudflare\Console;

use Elcreator\aCloudflare\Edge\IpActions;
use Elcreator\aCloudflare\Support\Lang;
use Illuminate\Console\Command;

/**
 * `cloudflare:expire`: delete the IP Access Rules whose local expiry has passed (Cloudflare rules
 * never expire on their own). Scheduled every five minutes; a failed delete is retried next run.
 */
class ExpireCommand extends Command
{
    public const NAME = 'cloudflare:expire';

    protected $signature = 'cloudflare:expire';

    protected $description = 'Lift the edge IP rules whose expiry has passed';

    public function handle(): int
    {
        try {
            $result = IpActions::make()->expire();
        } catch (\Throwable $e) {
            $this->error(Lang::get('cli_expire_failed', ['error' => $e->getMessage()]));

            return self::FAILURE;
        }

        $this->info(Lang::get('cli_expire_done', $result));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
