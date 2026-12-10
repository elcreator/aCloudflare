<?php

namespace Elcreator\aCloudflare\Console;

use Elcreator\aCloudflare\Edge\IpActions;
use Elcreator\aCloudflare\Security\Panic;
use Elcreator\aCloudflare\Support\Lang;
use Illuminate\Console\Command;

/**
 * `cloudflare:expire`: delete the IP Access Rules whose local expiry has passed and put back the
 * security level of a panic whose time is up (Cloudflare reverts neither on its own). Scheduled
 * every five minutes; a failed delete or revert is retried next run.
 */
class ExpireCommand extends Command
{
    public const NAME = 'cloudflare:expire';

    protected $signature = 'cloudflare:expire';

    protected $description = 'Lift the edge IP rules whose expiry has passed and end a timed-out "Under Attack"';

    public function handle(): int
    {
        $ok = true;

        try {
            $result = IpActions::make()->expire();
            $this->info(Lang::get('cli_expire_done', $result));
            $ok = $result['failed'] === 0;
        } catch (\Throwable $e) {
            $this->error(Lang::get('cli_expire_failed', ['error' => $e->getMessage()]));
            $ok = false;
        }

        // Separate: a failing IP lift must not keep a site in "Under Attack" past its time.
        try {
            $panic = Panic::make()->revertDue();

            if ($panic['released'] + $panic['failed'] > 0) {
                $this->info(Lang::get('cli_panic_done', $panic));
            }

            $ok = $ok && $panic['failed'] === 0;
        } catch (\Throwable $e) {
            $this->error(Lang::get('cli_panic_failed', ['error' => $e->getMessage()]));
            $ok = false;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
