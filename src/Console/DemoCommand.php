<?php

namespace Elcreator\aCloudflare\Console;

use Elcreator\aCloudflare\Analytics\GraphQl;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Doctor\ZoneDoctor;
use Elcreator\aCloudflare\Edge\IpActions;
use Elcreator\aCloudflare\Edge\Suggestions;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\Paths;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `cloudflare:demo --seed`: turn a throwaway site into the aCloudflare demo.
 *
 * Switches the API to the in-process simulator (`api.fake_api`, {@see FakeCloudflare}) in the site
 * override `core/custom/config/cms/settings/aCloudflare.php`, so the page, purges, rules and the
 * doctor work without network access; saves a dummy token, maps the simulator's zone, pins
 * `purge.site_url` (the demo runs on localhost, whose URLs are never purged otherwise), picks the CMS
 * task queue (the demo script runs its worker), adds a page with a cfImage picture, turns the real-IP override on and fills the purge
 * journal, IP rules, suggestions, token check, doctor and analytics. Re-running replaces only what an earlier seed wrote (ids kept in acf_state).
 */
class DemoCommand extends Command
{
    public const STATE_KEY = 'demo_seed';

    public const SITE_URL = 'https://example.com/';

    /** Documentation addresses (RFC 5737): never a real visitor. */
    public const RULE_IPS = ['203.0.113.7', '198.51.100.23'];

    public const IMAGE_ALIAS = 'cfimage-demo';

    public const SUGGESTION_IPS = ['203.0.113.50', '198.51.100.77'];

    /** Test seams: where the settings override and the token go; what clears the CMS config cache. */
    public static ?string $settingsFile = null;

    public static ?string $tokenFile = null;

    /** Where the demo picture goes (default: assets/images of the site). */
    public static ?string $imageDir = null;

    /** @var (\Closure(): void)|null */
    public static ?\Closure $invalidate = null;

    protected $signature = 'cloudflare:demo
        {--seed : Configure the simulated Cloudflare API and write the demo data}
        {--force : Seed even though a real API token is configured}';

    protected $description = 'Seed the aCloudflare demo (simulated Cloudflare API, sample data)';

    public function handle(): int
    {
        if (!$this->option('seed')) {
            $this->line('Nothing done. `cloudflare:demo --seed` switches this site to the simulated Cloudflare API and writes demo data.');

            return self::FAILURE;
        }

        if (!Config::fakeApi() && $this->tokens()->has() && !$this->option('force')) {
            $this->error('A Cloudflare API token is configured and the real API is in use: the demo would switch this site to the simulator. Use --force on a throwaway site only.');

            return self::FAILURE;
        }

        $this->settings();
        $this->token();
        $zones = ZoneMap::make();
        $zones->save(['example.com' => FakeCloudflare::ZONE_ID] + $zones->stored()['zones'], FakeCloudflare::ZONE_ID);
        $this->line('Zone map: default and example.com -> ' . FakeCloudflare::ZONE_ID . ' (simulated)');
        EdgeSettings::setEnabled(true);
        $this->line('Real visitor IP: on (only Cloudflare peers are believed)');

        $previous = (array) State::get(self::STATE_KEY, []);
        $purges = $this->purges($previous['purge_ids'] ?? []);
        $rules = $this->ipRules();
        $this->suggestions();

        State::put(self::STATE_KEY, ['purge_ids' => $purges, 'ip_ids' => $rules, 'page_id' => $previous['page_id'] ?? null, 'at' => gmdate(DATE_ATOM)]);
        $this->line('Purge journal: ' . count($purges) . ' entries; IP rules: ' . count($rules) . '; suggestions: ' . count(self::SUGGESTION_IPS));

        $this->attempt('cfImage demo page', fn () => $this->imagePage());
        $this->attempt('Token check', static fn () => (new TokenCheck())->run()['status'] ?? '');
        $this->attempt('Settings doctor', static fn () => count(ZoneDoctor::make()->run()) . ' zone(s) checked');
        $this->attempt('Edge analytics', static fn () => count(GraphQl::make()->refresh(null, true)) . ' zone(s) fetched');

        $this->info('Demo seeded. Cloudflare is simulated: nothing leaves this server.');

        return self::SUCCESS;
    }

    /** The site override with the simulator on; written whole, keeping the site's other settings. */
    private function settings(): void
    {
        $file = self::$settingsFile ?? Paths::core() . 'custom/config/cms/settings/aCloudflare.php';
        $current = is_file($file) ? (static fn () => require $file)() : [];
        $current = is_array($current) ? $current : [];
        // The raw setting: Config::tokenFile() would answer the real default path, not the demo's own file.
        $configured = trim((string) Config::get('token.file', ''));
        $tokenFile = $configured !== '' ? $configured : (self::$tokenFile ?? Paths::core() . 'custom/acloudflare/demo-token');

        $current['api'] = ['fake_api' => true] + (array) ($current['api'] ?? []) + (array) Config::get('api', []);
        $current['token'] = ['file' => $tokenFile] + (array) ($current['token'] ?? []) + (array) Config::get('token', []);
        $current['purge'] = (array) ($current['purge'] ?? []) + (array) Config::get('purge', []);
        // ci/demo.sh runs the CMS task worker, also when the build carries sTask.
        $current['queue'] = ['driver' => 'system'] + (array) ($current['queue'] ?? []) + (array) Config::get('queue', []);

        if (trim((string) ($current['purge']['site_url'] ?? '')) === '') {
            $current['purge']['site_url'] = self::SITE_URL;
        }

        foreach (['api', 'token', 'purge', 'queue'] as $key) {
            config([Config::KEY . '.' . $key => $current[$key]]);
        }

        $dir = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create ' . $dir);
        }

        $php = "<?php\n\n// aCloudflare site settings, written by `artisan cloudflare:demo --seed` (simulated Cloudflare API).\nreturn "
            . var_export($current, true) . ";\n";

        if (@file_put_contents($file, $php, LOCK_EX) === false) {
            throw new \RuntimeException('Cannot write ' . $file);
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }

        (self::$invalidate ?? static function (): void {
            $loader = 'EvolutionCMS\Bootstrap\EnvCacheLoader';

            if (class_exists($loader) && method_exists($loader, 'invalidate')) {
                $loader::invalidate(rtrim(Paths::base(), '/'));
            }
        })();

        $this->line('Settings: api.fake_api on, purge.site_url ' . $current['purge']['site_url'] . ' (' . $file . ')');
    }

    private function token(): void
    {
        $tokens = $this->tokens();

        if (!$tokens->has()) {
            $tokens->save('demo-' . bin2hex(random_bytes(12)));
        }

        $this->line('Token: ' . $tokens->masked() . ' (' . $tokens->source() . ', accepted by the simulator only)');
    }

    /** Built after the settings are written, so the demo token file is the one in use. */
    private function tokens(): TokenStore
    {
        return $this->laravel->bound(TokenStore::class) ? $this->laravel->make(TokenStore::class) : new TokenStore();
    }

    /**
     * Two weeks of journal rows (what the Purges list and the analytics annotations show), then one
     * real purge through Purger and the simulator.
     *
     * @param list<int> $previous ids written by an earlier seed
     * @return list<int>
     */
    private function purges(array $previous): array
    {
        if ($previous !== []) {
            DB::table(Purger::TABLE)->whereIn('id', array_map('intval', $previous))->delete();
        }

        $now = time();
        $base = rtrim(self::SITE_URL, '/');
        $rows = [
            [13, 'doc_save', ['/', '/news/', '/news/spring-sale/'], false, 'done', 1, null],
            [11, 'manual', ['/contacts/'], false, 'done', 1, null],
            [9, 'layout', null, true, 'done', 1, null],
            [7, 'doc_save', ['/', '/catalog/', '/catalog/bikes/'], false, 'done', 1, null],
            [6, 'doc_save', ['/news/'], false, 'failed', 1, 'Authentication error (10000)'],
            [4, 'doc_move', array_map(static fn ($i) => '/catalog/item-' . $i . '/', range(1, 40)), true, 'done', 1,
                'More than 10 batches: purged everything instead'],
            [2, 'doc_save', ['/', '/about/'], false, 'done', 2, null],
            [1, 'manual', ['/robots.txt'], false, 'done', 1, null],
        ];
        $ids = [];

        foreach ($rows as [$daysAgo, $reason, $paths, $everything, $status, $attempts, $error]) {
            $at = $now - $daysAgo * 86400 - random_int(0, 36000);
            $ids[] = (int) DB::table(Purger::TABLE)->insertGetId([
                'host' => 'example.com',
                'zone_id' => FakeCloudflare::ZONE_ID,
                'reason' => $reason,
                'urls' => $paths !== null ? json_encode(array_map(static fn ($p) => $base . $p, $paths), JSON_UNESCAPED_SLASHES) : null,
                'everything' => $everything ? 1 : 0,
                'status' => $status,
                'attempts' => $attempts,
                'cf_error' => $error,
                'created_at' => date('Y-m-d H:i:s', $at),
                'finished_at' => date('Y-m-d H:i:s', $at + 2),
            ]);
        }

        $before = (int) DB::table(Purger::TABLE)->max('id');
        $this->attempt('Live purge (simulated)', static function (): string {
            $outcomes = (new Purger(ZoneMap::make(), null, new UrlBuilder(self::SITE_URL)))
                ->purge([['reason' => 'manual', 'urls' => ['/', '/news/']]], true);

            return implode(', ', array_map(static fn ($o) => (string) ($o['status'] ?? '?'), $outcomes));
        });

        foreach (DB::table(Purger::TABLE)->where('id', '>', $before)->pluck('id') as $id) {
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /** @return list<int> */
    private function ipRules(): array
    {
        DB::table(IpActions::TABLE)->whereIn('ip', self::RULE_IPS)->delete();

        $actions = IpActions::make();
        $this->attempt('IP rule ' . self::RULE_IPS[0], static fn () => json_encode($actions->place(self::RULE_IPS[0], 'block', 'Demo: credential stuffing on /manager/', 86400, 'manager')));
        $this->attempt('IP rule ' . self::RULE_IPS[1], static fn () => json_encode($actions->place(self::RULE_IPS[1], 'challenge', 'Demo: scraper burst', 21600, 'aAnalytics')));

        return array_map('intval', DB::table(IpActions::TABLE)->whereIn('ip', self::RULE_IPS)->pluck('id')->all());
    }

    private function suggestions(): void
    {
        $now = time();
        Suggestions::add(['ip' => self::SUGGESTION_IPS[0], 'mode' => 'challenge', 'score' => 71, 'kinds' => ['scan'],
            'ttl' => 3600, 'note' => 'Demo: probing /wp-login.php and /.env'], $now - 1800);
        Suggestions::add(['ip' => self::SUGGESTION_IPS[1], 'mode' => 'block', 'score' => 93, 'kinds' => ['bruteforce'],
            'ttl' => 86400, 'note' => 'Demo: 40 failed manager logins in 5 minutes'], $now - 600);
    }

    /** The rows SiteContent's created hook writes (the insert above bypasses the model): ancestors' paths plus the self row. */
    private function closure(int $id, int $parent): void
    {
        if (!Schema::hasTable('site_content_closure')) {
            return;
        }

        $rows = DB::table('site_content_closure')->where('descendant', $parent)->get(['ancestor', 'depth'])
            ->map(static fn ($r): array => ['ancestor' => (int) $r->ancestor, 'descendant' => $id, 'depth' => (int) $r->depth + 1])->all();
        $rows[] = ['ancestor' => $id, 'descendant' => $id, 'depth' => 0];
        DB::table('site_content_closure')->insert($rows);
    }

    /** A page that prints a picture through `[[cfImage]]`, so the demo shows the helper's output. Idempotent. */
    private function imagePage(): string
    {
        $dir = rtrim(self::$imageDir ?? Paths::base() . 'assets/images', '/');
        $file = $dir . '/cfimage-demo.png';

        if (!is_file($file)) {
            if (!function_exists('imagecreatetruecolor')) {
                throw new \RuntimeException('GD is missing: no demo picture');
            }

            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new \RuntimeException('Cannot create ' . $dir);
            }

            $img = imagecreatetruecolor(1600, 900);

            for ($y = 0; $y < 900; $y += 5) {
                imagefilledrectangle($img, 0, $y, 1600, $y + 4, imagecolorallocate($img, 30 + intdiv($y, 6), 110 + intdiv($y, 12), 230 - intdiv($y, 6)));
            }

            imagefilledellipse($img, 1200, 260, 260, 260, imagecolorallocate($img, 255, 214, 90));
            imagepng($img, $file);
        }

        $content = '<p>This picture is printed by the cfImage snippet:</p>[[cfImage? &src=`/assets/images/cfimage-demo.png` &w=`800` &alt=`Demo picture`]]';
        $row = ['pagetitle' => 'cfImage demo', 'alias' => self::IMAGE_ALIAS, 'parent' => 0, 'published' => 1, 'cacheable' => 0, 'content' => $content];
        $row['template'] = (int) DB::table('site_content')->where('parent', 0)->where('alias', '!=', self::IMAGE_ALIAS)->orderBy('id')->value('template');

        foreach (['createdon' => time(), 'publishedon' => time(), 'createdby' => 1] as $column => $value) {
            if (Schema::hasColumn('site_content', $column)) {
                $row[$column] = $value;
            }
        }

        // Only the page this seeder created (id in demo_seed) is updated; a foreign page with the alias is left alone.
        $state = (array) State::get(self::STATE_KEY, []);
        $own = (int) ($state['page_id'] ?? 0);
        $taken = DB::table('site_content')->where('alias', self::IMAGE_ALIAS)->first();

        if ($own > 0 && $taken && (int) $taken->id === $own) {
            DB::table('site_content')->where('id', $own)->update($row);
        } elseif ($taken) {
            return 'skipped: a document with alias ' . self::IMAGE_ALIAS . ' already exists and is not the demo page';
        } else {
            $state['page_id'] = (int) DB::table('site_content')->insertGetId($row);
            $this->closure($state['page_id'], (int) $row['parent']);
            State::put(self::STATE_KEY, $state);
        }

        // The document alias map is cached: without this the new page answers 404 until the next save.
        try {
            evo()->clearCache('full');
        } catch (\Throwable) {
            // Not a full CMS (tests): nothing cached.
        }

        return self::IMAGE_ALIAS . ' (picture ' . basename($file) . ')';
    }

    /** Runs one step; a failure is reported and the seed goes on. */
    private function attempt(string $label, \Closure $step): void
    {
        try {
            $this->line($label . ': ' . $step());
        } catch (\Throwable $e) {
            $this->warn($label . ' failed: ' . $e->getMessage());
        }
    }
}
