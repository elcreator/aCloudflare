<?php

namespace Elcreator\aCloudflare\Redirects;

use Elcreator\aCloudflare\Edge\Signals;
use Elcreator\aCloudflare\Integrations\SSeo;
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
 */
final class NotFoundSuggestions
{
    /** acf_state: list of dismissed paths. */
    public const DISMISSED = 'redirect_suggestions_dismissed';

    public function __construct(private ?Sources $sources = null, private ?string $sseoClass = null)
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
        $list = [];

        foreach ($report as $row) {
            $address = Sources::oldAddress($row['path']);

            if ($address === null || isset($known[$address['path']]) || isset($dismissed[$address['path']])) {
                continue;
            }

            $list[] = ['path' => $address['path']] + $row;

            if (count($list) >= $limit) {
                break;
            }
        }

        return $list;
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

            foreach (['type' => $status, 'site_key' => 'default', 'created_at' => $now, 'updated_at' => $now] as $column => $value) {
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
