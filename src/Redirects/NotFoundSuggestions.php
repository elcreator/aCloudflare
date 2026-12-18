<?php

namespace Elcreator\aCloudflare\Redirects;

use Elcreator\aCloudflare\Edge\Signals;
use Elcreator\aCloudflare\Integrations\SSeo;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Rules\BypassRegistry;
use Elcreator\aCloudflare\Rules\Languages;
use Elcreator\aCloudflare\Rules\PathPlan;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\State;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Redirect suggestions from real 404 hits (aAnalytics' `notFoundReport()`, only when its signals
 * binding is there). An accepted one is written to sSeo's `s_redirects` when sSeo is installed,
 * so sSeo stays the place redirects are edited; otherwise to the package's own list.
 *
 * 404 paths are chosen by whoever sends the request: only those that pass
 * {@see Sources::reason()} are offered, and nothing is written without a person's click.
 * Addresses that answer 404 by design are left out: see {@see ownPaths()}.
 */
final class NotFoundSuggestions
{
    /** acf_state: list of dismissed paths. */
    public const DISMISSED = 'redirect_suggestions_dismissed';

    public function __construct(private ?Sources $sources = null, private ?string $sseoClass = null, private ?BypassRegistry $registry = null)
    {
    }

    public static function available(): bool
    {
        return Signals::available();
    }

    /**
     * Top 404 paths not yet redirected nor dismissed.
     *
     * @return list<array{path: string, hits: int, referrers: list<string>}>
     */
    public function list(int $limit = 50): array
    {
        $to = new \DateTimeImmutable();
        $report = Signals::notFoundReport($to->modify('-' . Config::redirectsSuggestionDays() . ' days'), $to, max($limit * 2, 100));

        if ($report === null) {
            return [];
        }

        $known = [];

        foreach ($this->sources()->collect()['items'] as $item) {
            $known[$item['path']] = true;
        }

        $dismissed = array_flip(self::dismissed());
        $own = $this->ownPaths();
        $languages = Languages::detect();
        $list = [];

        foreach ($report as $row) {
            $address = Sources::oldAddress($row['path']);

            if ($address === null || isset($known[$address['path']]) || isset($dismissed[$address['path']])) {
                continue;
            }

            foreach ($languages?->variants($address['path']) ?? [$address['path']] as $path) {
                if (PathPlan::excluded($path, $own)) {
                    continue 2;
                }
            }

            $list[] = ['path' => $address['path']] + $row;

            if (count($list) >= $limit) {
                break;
            }
        }

        return $list;
    }

    /**
     * Paths (a trailing `*` is a prefix) where a 404 is no lost page: the installer, deleted after
     * use, and the manager; endpoints of the installed packages, which refuse a plain GET (the
     * aAnalytics beacon names its own on `aCloudflare.CollectBypass`); the site's error page.
     *
     * @return list<string>
     */
    private function ownPaths(): array
    {
        $paths = [];

        try {
            foreach (($this->registry ?? new BypassRegistry())->collect()['sources'] as $name => $entries) {
                // A person's own exclusions are pages, and a moved page is worth a redirect.
                if ($name !== 'user') {
                    $paths = [...$paths, ...$entries['paths']];
                }
            }
        } catch (\Throwable) {
            $paths = BypassRegistry::core()['paths'];
        }

        try {
            $url = (new UrlBuilder())->forDocument((int) evo()->getConfig('error_page', 0));
            $path = $url !== null ? rtrim((string) parse_url($url, PHP_URL_PATH), '/') : '';

            if ($path !== '') {
                $paths[] = $path;
                $paths[] = $path . '/';
            }
        } catch (\Throwable) {
            // No error page known: nothing to leave out.
        }

        return $paths;
    }

    /**
     * Turn a 404 path into a redirect. Inputs must be validated by the caller.
     *
     * @return string where it went: `sseo` or `list`
     */
    public function accept(string $path, string $target, int $status): string
    {
        if ((new SSeo($this->sseoClass))->available() && $this->writeSSeo($path, $target, $status)) {
            return 'sseo';
        }

        RedirectList::put('', $path, $target, $status, 'suggestion');

        return 'list';
    }

    public static function dismiss(string $path): void
    {
        $list = self::dismissed();
        $list[] = $path;
        State::put(self::DISMISSED, array_slice(array_values(array_unique($list)), -500));
    }

    /** @return list<string> */
    public static function dismissed(): array
    {
        $list = State::get(self::DISMISSED, []);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /**
     * A row in sSeo's table, by the columns the roadmap names (`old_url`, `new_url`, `type`,
     * `site_key`; UNVERIFIED). A plain insert: sSeo's model events do not fire.
     */
    private function writeSSeo(string $path, string $target, int $status): bool
    {
        try {
            $columns = array_flip(Schema::getColumnListing(Sources::SSEO_TABLE));

            if (!isset($columns['old_url'], $columns['new_url'])) {
                return false;
            }

            $row = ['old_url' => $path, 'new_url' => $target];
            $now = date('Y-m-d H:i:s');

            // 'all': the report gives a path, not the site; sSeo matches only `all` without sMultisite.
            foreach (['type' => $status, 'site_key' => 'all', 'created_at' => $now, 'updated_at' => $now] as $column => $value) {
                if (isset($columns[$column])) {
                    $row[$column] = $value;
                }
            }

            $existing = DB::table(Sources::SSEO_TABLE)->where('old_url', $path)->value('id');

            if ($existing !== null) {
                unset($row['created_at']);
                DB::table(Sources::SSEO_TABLE)->where('id', $existing)->update($row);
            } else {
                DB::table(Sources::SSEO_TABLE)->insert($row);
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function sources(): Sources
    {
        return $this->sources ??= new Sources($this->sseoClass);
    }
}
