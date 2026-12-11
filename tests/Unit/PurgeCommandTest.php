<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Console\PurgeCommand;
use Elcreator\aCloudflare\Console\StatusCommand;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** @return array{int, string} exit code and output */
function acfRunCommand(AcfTestApp $app, Command $command, array $input = []): array
{
    $command->setLaravel($app);
    $output = new BufferedOutput();
    $code = $command->run(new ArrayInput($input), $output);

    return [$code, $output->fetch()];
}

function acfCliZones(): ZoneMap
{
    $map = new ZoneMap(acfTempDir() . '/zones.php', [['key' => 'example.com', 'hosts' => ['example.com']]]);
    $map->save([], '11111111111111111111111111111111');

    return $map;
}

beforeEach(function () {
    $this->app = acfReset();
    $this->app->console = true;
    config(['cms.settings.aCloudflare.purge' => ['window' => 60]]);
    $this->zones = acfCliZones();
    $this->bindPurger = function (array $responses, ?array &$history = null): void {
        $client = new Client('tok-test', acfMockHandler($responses, $history));
        $this->app->instance(Purger::class, new Purger($this->zones, $client, new UrlBuilder('https://example.com/')));
    };
});

it('purges URLs now, ignoring the merge window', function () {
    ($this->bindPurger)([acfCfOk([]), acfCfOk([])], $history);

    [$first] = acfRunCommand($this->app, new PurgeCommand(), ['--url' => ['/a']]);
    [$code, $out] = acfRunCommand($this->app, new PurgeCommand(), ['--url' => ['/b', 'https://example.com/c']]);

    expect($first)->toBe(0)
        ->and($code)->toBe(0)
        ->and($history)->toHaveCount(2)
        ->and(json_decode((string) $history[1]->getBody(), true))->toBe(['files' => ['https://example.com/b', 'https://example.com/c']])
        ->and($out)->toContain('2 URL(s)')->and($out)->toContain('done');
});

it('purges everything', function () {
    ($this->bindPurger)([acfCfOk([])], $history);

    [$code, $out] = acfRunCommand($this->app, new PurgeCommand(), ['--all' => true]);

    expect($code)->toBe(0)
        ->and(json_decode((string) $history[0]->getBody(), true))->toBe(['purge_everything' => true])
        ->and($out)->toContain('everything');
});

it('purges a document by its URL', function () {
    ($this->bindPurger)([acfCfOk([])], $history);
    AcfTestCore::$urls = [5 => 'https://example.com/news/'];

    [$code] = acfRunCommand($this->app, new PurgeCommand(), ['--doc' => ['5']]);
    [$missing, $out] = acfRunCommand($this->app, new PurgeCommand(), ['--doc' => ['6']]);

    expect($code)->toBe(0)
        ->and(json_decode((string) $history[0]->getBody(), true))->toBe(['files' => ['https://example.com/news/']])
        ->and($missing)->toBe(1)
        ->and($out)->toContain('No URL could be built for document 6');
});

it('wants exactly one of --url, --doc and --all', function () {
    ($this->bindPurger)([], $history);

    [$none, $out] = acfRunCommand($this->app, new PurgeCommand());
    [$two] = acfRunCommand($this->app, new PurgeCommand(), ['--all' => true, '--url' => ['/a']]);

    expect($none)->toBe(Command::INVALID)
        ->and($two)->toBe(Command::INVALID)
        ->and($out)->toContain('exactly one of')
        ->and($history)->toBe([]);
});

it('fails when Cloudflare refuses', function () {
    ($this->bindPurger)([acfCfError(403, 10000, 'Authentication error')]);

    [$code, $out] = acfRunCommand($this->app, new PurgeCommand(), ['--url' => ['/a']]);

    expect($code)->toBe(1)->and($out)->toContain('failed');
});

it('shows the token, zones, queue and recent purges without calling the API', function () {
    ($this->bindPurger)([acfCfOk([])], $history);
    acfRunCommand($this->app, new PurgeCommand(), ['--url' => ['/a']]);

    $this->app->instance(TokenStore::class, new TokenStore(acfTempDir() . '/none.env', '', null, null, fn () => 'tok-abcdefghijklmnopqrstuvwxyz'));
    $this->app->instance(ZoneMap::class, $this->zones);

    [$code, $out] = acfRunCommand($this->app, new StatusCommand());

    expect($code)->toBe(0)
        ->and($history)->toHaveCount(1)
        ->and($out)->toContain('tok-********wxyz (env)')
        ->and($out)->not->toContain('tok-abcdefghijklmnopqrstuvwxyz')
        ->and($out)->toContain('11111111111111111111111111111111')
        ->and($out)->toContain('not run recently')
        ->and($out)->toContain('Queue: system')
        ->and($out)->toContain('cli');
});
