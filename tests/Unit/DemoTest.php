<?php

use Elcreator\aCloudflare\Analytics\GraphQl;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Console\DemoCommand;
use Elcreator\aCloudflare\Doctor\ZoneDoctor;
use Elcreator\aCloudflare\Edge\IpActions;
use Elcreator\aCloudflare\Edge\Suggestions;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Database\Capsule\Manager as Capsule;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** @return array{int, string} */
function acfDemo(AcfTestApp $app, array $input = ['--seed' => true]): array
{
    $command = new DemoCommand();
    $command->setLaravel($app);
    $output = new BufferedOutput();
    $code = $command->run(new ArrayInput($input), $output);

    return [$code, $output->fetch()];
}

beforeEach(function () {
    $this->app = acfReset();
    $this->app->console = true;
    $this->dir = acfTempDir();
    $this->invalidated = 0;
    // What the CMS merges from the package's config file.
    config([Config::KEY => require dirname(__DIR__, 2) . '/config/aCloudflare.php']);
    DemoCommand::$settingsFile = $this->dir . '/settings/aCloudflare.php';
    DemoCommand::$tokenFile = $this->dir . '/secret/demo-token';
    DemoCommand::$imageDir = $this->dir . '/www/assets/images';
    DemoCommand::$invalidate = function (): void {
        $this->invalidated++;
    };
    EdgeSettings::useDir($this->dir . '/edge');
    $this->app->bind(TokenStore::class, fn () => new TokenStore($this->dir . '/none.env', Config::tokenFile(), $this->dir . '/www', $this->dir . '/www/core/', static fn () => null));
    $this->zones = new ZoneMap($this->dir . '/zones.php', [['key' => 'example.com', 'hosts' => ['example.com']]]);
    $this->app->instance(ZoneMap::class, $this->zones);
    // Fresh per resolution: each artisan run talks to a fresh simulator.
    $this->app->bind(IpActions::class, fn () => new IpActions(null, $this->zones, acfEdgePolicy()));
    $this->app->bind(ZoneDoctor::class, fn () => new ZoneDoctor(null, $this->zones));
    $this->app->bind(GraphQl::class, fn () => new GraphQl(null, $this->zones));
});

afterEach(function () {
    DemoCommand::$settingsFile = DemoCommand::$tokenFile = DemoCommand::$invalidate = DemoCommand::$imageDir = null;
    EdgeSettings::useDir(null);
});

it('does nothing without --seed', function () {
    [$code, $out] = acfDemo($this->app, []);

    expect($code)->toBe(1)
        ->and($out)->toContain('--seed')
        ->and(is_file(DemoCommand::$settingsFile))->toBeFalse()
        ->and(Capsule::table(Purger::TABLE)->count())->toBe(0);
});

it('refuses to switch a site with a real token to the simulator unless forced', function () {
    config(['cms.settings.aCloudflare.token' => ['file' => $this->dir . '/secret/real-token']]);
    mkdir($this->dir . '/secret');
    file_put_contents($this->dir . '/secret/real-token', "real-token-value\n");

    [$code, $out] = acfDemo($this->app);

    expect($code)->toBe(1)
        ->and($out)->toContain('--force')
        ->and(is_file(DemoCommand::$settingsFile))->toBeFalse();
});

it('seeds the simulator settings, zone, journal, IP rules, suggestions and the stored checks', function () {
    [$code, $out] = acfDemo($this->app);

    $settings = require DemoCommand::$settingsFile;

    expect($code)->toBe(0)
        ->and($out)->not->toContain('failed:')
        ->and($settings['api']['fake_api'])->toBeTrue()
        ->and($settings['api']['base_url'])->toBe('https://api.cloudflare.com/client/v4')
        ->and($settings['purge']['site_url'])->toBe(DemoCommand::SITE_URL)
        ->and($settings['purge']['window'])->toBe(3)
        ->and($settings['queue']['driver'])->toBe('system')
        ->and($settings['token']['file'])->toBe(DemoCommand::$tokenFile)
        ->and(Config::fakeApi())->toBeTrue()
        ->and($this->invalidated)->toBe(1)
        ->and(trim((string) file_get_contents(DemoCommand::$tokenFile)))->toStartWith('demo-')
        ->and($this->zones->zoneForHost('example.com'))->toBe(FakeCloudflare::ZONE_ID)
        ->and(EdgeSettings::enabled())->toBeTrue();

    $jobs = Capsule::table(Purger::TABLE)->get();
    $live = $jobs->where('reason', 'manual')->where('urls', json_encode(['https://example.com/', 'https://example.com/news/'], JSON_UNESCAPED_SLASHES));

    expect($jobs->count())->toBe(9)
        ->and($jobs->pluck('status')->unique()->sort()->values()->all())->toBe(['done', 'failed'])
        ->and($live->first()->status ?? null)->toBe('done')
        ->and(Capsule::table(IpActions::TABLE)->whereNull('lifted_at')->pluck('ip')->sort()->values()->all())->toBe(['198.51.100.23', '203.0.113.7'])
        ->and(Capsule::table(IpActions::TABLE)->whereNotNull('cf_rule_id')->count())->toBe(2)
        ->and(array_column(Suggestions::list(), 'ip'))->toBe(['198.51.100.77', '203.0.113.50'])
        ->and(State::get(TokenCheck::STATE_KEY)['status'] ?? null)->toBe('active')
        ->and(ZoneDoctor::state())->toHaveKey(FakeCloudflare::ZONE_ID)
        ->and(GraphQl::stored())->toHaveKey(FakeCloudflare::ZONE_ID);
});

it('seeds one cfImage demo page and its picture, also when run again', function () {
    acfDemo($this->app);
    Capsule::table('site_content')->where('alias', DemoCommand::IMAGE_ALIAS)->update(['content' => 'stale']);
    acfDemo($this->app);

    $pages = Capsule::table('site_content')->where('alias', DemoCommand::IMAGE_ALIAS)->get();

    expect($pages)->toHaveCount(1)
        ->and($pages->first()->content)->toContain('[[cfImage? &src=`/assets/images/cfimage-demo.png`')
        ->and($pages->first()->published)->toBe(1)
        ->and($pages->first()->cacheable)->toBe(0)
        ->and(getimagesize($this->dir . '/www/assets/images/cfimage-demo.png')[0])->toBe(1600);
});

it('writes the closure rows of the cfImage demo page', function () {
    $schema = Capsule::schema();
    $schema->create('site_content_closure', function ($t) {
        $t->integer('ancestor');
        $t->integer('descendant');
        $t->integer('depth');
    });

    acfDemo($this->app);
    $id = (int) Capsule::table('site_content')->where('alias', DemoCommand::IMAGE_ALIAS)->value('id');
    acfDemo($this->app);

    expect(Capsule::table('site_content_closure')->where('descendant', $id)->get(['ancestor', 'depth'])->map(fn ($r) => [(int) $r->ancestor, (int) $r->depth])->all())->toBe([[$id, 0]]);
    $schema->drop('site_content_closure');
});

it('leaves a foreign document with the cfImage demo alias untouched', function () {
    $id = Capsule::table('site_content')->insertGetId(['pagetitle' => 'Mine', 'alias' => DemoCommand::IMAGE_ALIAS, 'parent' => 5, 'published' => 0, 'content' => 'keep']);

    acfDemo($this->app);

    $page = Capsule::table('site_content')->where('alias', DemoCommand::IMAGE_ALIAS)->get();

    expect($page)->toHaveCount(1)
        ->and($page->first()->id)->toBe($id)
        ->and($page->first()->content)->toBe('keep')
        ->and($page->first()->parent)->toBe(5)
        ->and(State::get(DemoCommand::STATE_KEY)['page_id'] ?? null)->toBeNull();
});

it('replaces only its own rows when run again and keeps other settings of the override', function () {
    mkdir(dirname(DemoCommand::$settingsFile), 0777, true);
    file_put_contents(DemoCommand::$settingsFile, "<?php return ['analytics' => ['widget' => false], 'purge' => ['site_url' => 'https://shop.example.org/']];");
    $foreign = Capsule::table(Purger::TABLE)->insertGetId(['host' => 'example.com', 'reason' => 'doc_save', 'status' => 'done', 'urls' => '[]']);

    acfDemo($this->app);
    [$code] = acfDemo($this->app);

    $settings = require DemoCommand::$settingsFile;

    expect($code)->toBe(0)
        ->and(Capsule::table(Purger::TABLE)->count())->toBe(10)
        ->and(Capsule::table(Purger::TABLE)->where('id', $foreign)->exists())->toBeTrue()
        ->and(Capsule::table(IpActions::TABLE)->count())->toBe(2)
        ->and($settings['analytics'])->toBe(['widget' => false])
        ->and($settings['purge']['site_url'])->toBe('https://shop.example.org/');
});
