<?php

namespace Elcreator\aCloudflare\Console;

use Elcreator\aCloudflare\Doctor\OriginCheck;
use Elcreator\aCloudflare\Doctor\TemplateScan;
use Elcreator\aCloudflare\Doctor\ZoneDoctor;
use Elcreator\aCloudflare\Support\Lang;
use Illuminate\Console\Command;

/**
 * `cloudflare:doctor`: read the zone settings and compare them with the recommendations, check
 * the origin and scan templates. Reports only; a setting changes only with `--fix=<key>` and
 * `--zone=<id>` (plus `--value=` for another allowed value than the recommendation). Running it also records the site URL console workers build purges with, which
 * the manager page cannot see from a web request.
 */
class DoctorCommand extends Command
{
    public const NAME = 'cloudflare:doctor';

    protected $signature = 'cloudflare:doctor
        {--zone= : Only this zone id (required with --fix)}
        {--fix= : Set the recommended value of this setting (e.g. always_use_https)}
        {--value= : With --fix: set this allowed value instead (e.g. --fix=browser_cache_ttl --value=14400)}
        {--network : Also fetch the site through Cloudflare and look up the www name}
        {--scan : Also list documents that must not be cached at the edge}';

    protected $description = 'Compare zone settings with the recommendations and check the origin';

    private const MARK = ['ok' => '[ok]  ', 'warn' => '[warn]', 'bad' => '[bad] ', 'info' => '[info]', 'unknown' => '[?]   ', 'unavailable' => '[n/a] '];

    public function handle(): int
    {
        $doctor = ZoneDoctor::make();
        $zone = is_string($this->option('zone')) && $this->option('zone') !== '' ? strtolower((string) $this->option('zone')) : null;
        $fix = is_string($this->option('fix')) ? trim((string) $this->option('fix')) : '';

        if ($fix !== '') {
            return $this->fix($doctor, $zone, $fix);
        }

        $origin = OriginCheck::make();
        $origin->recordCli();
        $doctor->run($zone);
        $failed = 0;

        foreach (ZoneDoctor::report() as $report) {
            if ($zone !== null && $report['zone'] !== $zone) {
                continue;
            }

            $this->line('Zone ' . $report['zone']);

            if ($report['error'] !== null) {
                $this->warn('  ' . $report['error']);
                $failed++;
                continue;
            }

            foreach ($report['items'] as $item) {
                $this->line('  ' . self::MARK[$item['status']] . ' ' . $item['title'] . ': ' . self::value($item['value'])
                    . ($item['fix'] !== null ? ' -> ' . self::value($item['fix']) . ' (--fix=' . $item['key'] . ')' : ''));
            }
        }

        $this->line('Origin');
        $items = $origin->local();

        // network() includes the image checks; without it they are added here (a folder scan, fine in a CLI run).
        $items = $this->option('network') ? [...$items, ...$origin->network()['items']] : [...$items, ...OriginCheck::images()];

        foreach ($items as $item) {
            $this->line('  ' . (self::MARK[$item['status']] ?? '') . ' ' . $item['text']
                . (isset($item['snippet']) ? ' (php artisan ' . ServerCommand::NAME . ' --' . $item['snippet'] . ')' : ''));
        }

        if ($this->option('scan')) {
            $this->scan();
        }

        // Findings are advice; only a zone that could not be read fails the command.
        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function fix(ZoneDoctor $doctor, ?string $zone, string $key): int
    {
        if ($zone === null) {
            $this->error('--fix needs --zone=<id>.');

            return self::FAILURE;
        }

        try {
            if (!isset(ZoneDoctor::state()[$zone])) {
                $doctor->run($zone);
            }

            $value = is_string($this->option('value')) && trim((string) $this->option('value')) !== '' ? (string) $this->option('value') : null;
            $result = $doctor->fix($zone, $key, $value);
        } catch (\InvalidArgumentException $e) {
            $this->error(match ($e->getMessage()) {
                'zone' => Lang::get('doctor_invalid_zone'),
                'value' => Lang::get('doctor_invalid_value') . ' ' . implode(', ', array_map('strval', ZoneDoctor::OPTIONS[$key] ?? [])),
                'unchecked' => Lang::get('doctor_invalid_unchecked'),
                default => Lang::get('doctor_invalid_key'),
            });

            return self::FAILURE;
        }

        $this->line($zone . ' ' . $key . ': ' . $result['status'] . (isset($result['error']) ? ' - ' . $result['error'] : ''));

        return in_array($result['status'], ['fixed', 'unchanged'], true) ? self::SUCCESS : self::FAILURE;
    }

    /** One line per snippet: its problems and every place it is called from. */
    private function groups(array $reasons): void
    {
        foreach (TemplateScan::groups($reasons) as $group) {
            $this->line('    ' . ($group['name'] !== '' ? $group['name'] . ': ' : '') . implode(', ', $group['reasons']) . ' in ' . implode(', ', $group['where']));
        }
    }

    private function scan(): void
    {
        $scan = (new TemplateScan())->scan();
        $this->line('Templates (' . $scan['total'] . ' documents not to cache at the edge)');

        foreach ($scan['templates'] as $template) {
            $this->line('  #' . $template['id'] . ' ' . $template['name'] . ': ' . $template['documents'] . ' documents');
            $this->groups($template['reasons']);
        }

        foreach ($scan['documents'] as $group) {
            $urls = array_filter(array_column($group['sample'], 'url'));
            $this->line('  page content: ' . $group['documents'] . ' documents' . ($urls !== [] ? ' (' . implode(', ', $urls) . ($group['documents'] > count($urls) ? ', ...' : '') . ')' : ''));
            $this->groups($group['reasons']);
        }

        if (TemplateScan::found($scan, 'csrf')) {
            $this->warn(Lang::get('doctor_advice_csrf'));
        }
    }

    private static function value(mixed $value): string
    {
        return $value === null ? '-' : (is_scalar($value) ? (string) $value : (string) json_encode($value));
    }
}
