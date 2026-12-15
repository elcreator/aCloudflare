<?php

namespace Elcreator\aCloudflare\Console;

use Elcreator\aCloudflare\Manager\Dashboard;
use Elcreator\aCloudflare\Queue\Dispatcher;
use Elcreator\aCloudflare\Rules\CacheRuleBuilder;
use Elcreator\aCloudflare\Rules\PathPlan;
use Elcreator\aCloudflare\Rules\RuleSync;
use Illuminate\Console\Command;

/**
 * `cloudflare:rules`: show the cache rules the package would send (default, no API call), apply
 * them now or through the queue, or remove them. `--refresh` runs every hour from the scheduler
 * (`rules.auto_refresh`). Only the package's own rules are ever touched.
 */
class RulesCommand extends Command
{
    public const NAME = 'cloudflare:rules';

    protected $signature = 'cloudflare:rules
        {--preview : Show the rules that would be sent (the default)}
        {--apply : Create or update the rules in every mapped zone}
        {--refresh : Add exclusions missing from rules already live; any other difference waits for --apply}
        {--remove : Delete the package\'s rules}
        {--queue : With --apply, push the sync to the queue instead of running it now}
        {--zone= : Only this zone id}';

    protected $description = 'Preview, apply or remove the HTML cache rule';

    public function handle(): int
    {
        $sync = RuleSync::make();
        $zone = is_string($this->option('zone')) && $this->option('zone') !== '' ? strtolower((string) $this->option('zone')) : null;

        if ($this->option('apply') && $this->option('queue')) {
            $id = Dispatcher::push(RuleSync::JOB, $zone !== null ? ['zone' => $zone] : [], RuleSync::KEY);
            $this->line('Queued' . ($id !== null ? ' (task ' . $id . ')' : '') . '.');

            return self::SUCCESS;
        }

        $refresh = $this->option('refresh') && !$this->option('apply') && !$this->option('remove');

        if ($refresh || $this->option('apply') || $this->option('remove')) {
            $results = $refresh ? $sync->refresh($zone) : ($this->option('remove') ? $sync->remove($zone) : $sync->apply($zone));

            if ($refresh && $results === []) {
                $this->line('No live rule is out of date.');

                return self::SUCCESS;
            }

            if ($results === []) {
                $this->warn('No mapped zone.');

                return self::FAILURE;
            }

            foreach ($results as $result) {
                $changes = [];

                foreach ($result['changes'] as $ref => $change) {
                    $changes[] = $ref . ' ' . $change;
                }

                $this->line($result['zone'] . ': ' . $result['status'] . ($changes !== [] ? ' (' . implode(', ', $changes) . ')' : '')
                    . (isset($result['error']) ? ' - ' . $result['error'] : ''));
            }

            return in_array('failed', array_column($results, 'status'), true) ? self::FAILURE : self::SUCCESS;
        }

        $plans = $sync->preview($zone);

        if ($plans === []) {
            $this->warn('No mapped zone.');

            return self::FAILURE;
        }

        $state = RuleSync::state();
        $suggestions = $sync->registry()->suggestions();

        foreach ($plans as $plan) {
            $applied = $state[$plan['zone']] ?? null;
            $this->line('Zone ' . $plan['zone'] . ' (' . implode(', ', $plan['hosts']) . ')');
            $this->line('  applied: ' . ($applied === null ? 'never' : (($applied['active'] ?? false) ? 'yes' : 'no') . ', ' . (($applied['hash'] ?? null) === $plan['hash'] ? 'current' : 'out of date')));
            $alt = $plan['alternative'];
            $this->line('  shape: ' . $plan['mode'] . ' (' . $alt['mode'] . ': ' . ($alt['length'] !== null ? $alt['length'] . ' chars' : $alt['note']) . ')');

            if ($plan['mode'] === PathPlan::ALLOW && $plan['page_owners'] !== []) {
                $this->warn('  ' . implode(', ', $plan['page_owners']) . ' serve pages that are not documents: this rule does not cache them');
            }

            $suggested = array_column(Dashboard::ruleParts($plan, $suggestions)['suggested'], 'value');

            if ($suggested !== []) {
                $this->warn('  cached, worth a look (not HTML or not cached by Evo; exclude on the Cache rules tab if they hold a form or a cart): ' . implode(' ', $suggested));
            }

            if ($plan['response_rules'] !== []) {
                $uncached = $sync->registry()->uncachedPages();
                $this->line('  pages Evo does not cache: not cached at the edge (' . CacheRuleBuilder::UNCACHED_HEADER . ' header, response rule '
                    . (($applied['uncached'] ?? false) === true ? 'applied' : 'not applied yet') . '): ' . count($uncached)
                    . ($uncached !== [] ? ' - ' . implode(' ', array_slice(array_column($uncached, 'path'), 0, 20)) . (count($uncached) > 20 ? ' ...' : '') : ''));
            }

            if ($plan['too_long']) {
                $this->error('  too long: ' . $plan['length'] . ' > ' . $plan['max_length'] . ' chars, apply refuses this zone');
            }

            $this->line('  expression (' . $plan['length'] . ' chars):');
            $this->line('  ' . $plan['expression']);
            $this->line('  rules: ' . json_encode($plan['rules'], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            if ($plan['response_rules'] !== []) {
                $this->line('  response rules: ' . json_encode($plan['response_rules'], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            }
        }

        return self::SUCCESS;
    }
}
