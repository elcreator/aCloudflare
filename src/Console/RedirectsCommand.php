<?php

namespace Elcreator\aCloudflare\Console;

use Elcreator\aCloudflare\Queue\Dispatcher;
use Elcreator\aCloudflare\Redirects\RedirectSync;
use Illuminate\Console\Command;

/**
 * `cloudflare:redirects`: show the redirect rules the package would send (default, no API call),
 * send them now or through the queue, or remove them. Only the package's own rules are touched.
 */
class RedirectsCommand extends Command
{
    public const NAME = 'cloudflare:redirects';

    protected $signature = 'cloudflare:redirects
        {--preview : Show the redirects that would be sent (the default)}
        {--apply : Create, update or delete the redirect rules in every mapped zone}
        {--remove : Delete the package\'s redirect rules}
        {--queue : With --apply, push the sync to the queue instead of running it now}
        {--zone= : Only this zone id}';

    protected $description = 'Preview, apply or remove the edge redirects (Single Redirects)';

    public function handle(): int
    {
        $sync = RedirectSync::make();
        $zone = is_string($this->option('zone')) && $this->option('zone') !== '' ? strtolower((string) $this->option('zone')) : null;

        if ($this->option('apply') && $this->option('queue')) {
            $id = Dispatcher::push(RedirectSync::JOB, $zone !== null ? ['zone' => $zone] : [], RedirectSync::KEY);
            $this->line('Queued' . ($id !== null ? ' (task ' . $id . ')' : '') . '.');

            return self::SUCCESS;
        }

        if ($this->option('apply') || $this->option('remove')) {
            $results = $this->option('remove') ? $sync->remove($zone) : $sync->apply($zone);

            if ($results === []) {
                $this->warn('No mapped zone.');

                return self::FAILURE;
            }

            foreach ($results as $result) {
                $this->line($result['zone'] . ': ' . $result['status']
                    . (isset($result['live']) ? ' (' . $result['live'] . ' live' . (($result['over'] ?? 0) > 0 ? ', ' . $result['over'] . ' over the quota' : '') . ')' : '')
                    . ', ' . count($result['changes']) . ' change(s)');

                if (isset($result['error'])) {
                    $this->warn('  ' . $result['error']);
                }
            }

            return in_array('failed', array_column($results, 'status'), true) ? self::FAILURE : self::SUCCESS;
        }

        $built = $sync->build($zone);

        if ($built['plans'] === []) {
            $this->warn('No mapped zone.');

            return self::FAILURE;
        }

        $state = RedirectSync::state();
        $this->line('sSeo: ' . ($built['sseo'] ? 'included' : 'not installed'));

        foreach ($built['plans'] as $plan) {
            $applied = $state[$plan['zone']] ?? null;
            $this->line('Zone ' . $plan['zone'] . ': ' . count($plan['items']) . ' to send'
                . ($plan['over'] !== [] ? ', ' . count($plan['over']) . ' over the quota of ' . $plan['limit'] : '')
                . ', applied: ' . ($applied === null ? 'never' : (($applied['hash'] ?? null) === $plan['hash'] ? 'current' : 'out of date')));

            foreach ($plan['items'] as $item) {
                $this->line('  ' . $item['status'] . ' ' . $item['path'] . ' -> ' . $item['target'] . ' [' . $item['source'] . ']');
            }

            foreach ($plan['over'] as $item) {
                $this->line('  (over quota) ' . $item['status'] . ' ' . $item['path'] . ' -> ' . $item['target'] . ' [' . $item['source'] . ']');
            }
        }

        foreach ($built['skipped'] as $skipped) {
            $this->line('Skipped [' . $skipped['source'] . '] ' . $skipped['value'] . ': ' . $skipped['reason']);
        }

        return self::SUCCESS;
    }
}
