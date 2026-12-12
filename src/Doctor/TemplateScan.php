<?php

namespace Elcreator\aCloudflare\Doctor;

use Closure;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Finds documents that Evo calls cacheable but that must not be cached at the edge, because
 * their output differs per visitor or carries a cookie:
 * - `[!snippet!]` calls still run on Evo cache hits (per-visitor output on a "cacheable" page);
 * - `csrf_token()` / `@csrf` / `csrf_field()` start a session for an anonymous visitor;
 * - a snippet calling `sendRedirect()` emits `evo_session` on an anonymous redirect.
 *
 * Sources: DB templates and their Blade view files (resolved through the view factory, seam
 * `$viewSource`), chunks (followed through `{{name}}` / `getChunk('name')`, also chunk in chunk),
 * snippets (for sendRedirect) and document content (for `[!...!]`). Partials a Blade view
 * `@include`s are not followed. Only documents the HTML rule would cache are listed: published,
 * not deleted, cacheable and text/html. Reports per template with a count and a capped sample,
 * since one layout may cover the whole site. Local DB/file reads only.
 */
class TemplateScan
{
    private const UNCACHED = '/\[!\s*([A-Za-z0-9_.\-]+)/';

    private const CSRF = '/csrf_token\s*\(|@csrf\b|csrf_field\s*\(/';

    private const REDIRECT = '/sendRedirect\s*\(/';

    private const SNIPPET_CALL = '/\[[\[!]\s*([A-Za-z0-9_.\-]+)/';

    private const CHUNK_CALL = '/\{\{\s*([A-Za-z0-9_.\-]+)|getChunk\(\s*[\'"]([^\'"]+)[\'"]/';

    /** @var Closure(object): string */
    private Closure $viewSource;

    /** @param (Closure(object): string)|null $viewSource template row -> its Blade view source ('' when none) */
    public function __construct(?Closure $viewSource = null, private int $sample = 10)
    {
        $this->viewSource = $viewSource ?? Closure::fromCallable([self::class, 'defaultViewSource']);
    }

    /**
     * @return array{templates: list<array{id: int, name: string, reasons: list<array{reason: string, via: string}>,
     *     documents: int, sample: list<array{id: int, title: string, url: ?string}>}>,
     *     documents: list<array{id: int, title: string, url: ?string, reasons: list<array{reason: string, via: string}>}>,
     *     total: int}
     */
    public function scan(): array
    {
        $redirecting = $this->redirectingSnippets();
        $chunks = $this->chunkReasons($redirecting);
        $templates = [];
        $total = 0;

        foreach ($this->rows('site_templates', ['id', 'templatename', 'templatealias', 'content']) as $row) {
            $source = (string) ($row->content ?? '');
            $reasons = self::reasons($source, $redirecting, $chunks, 'template');
            $view = '';

            try {
                $view = ($this->viewSource)($row);
            } catch (\Throwable) {
                // An unreadable view counts as none.
            }

            if ($view !== '') {
                $reasons = [...$reasons, ...self::reasons($view, $redirecting, $chunks, 'view')];

                if (preg_match(self::REDIRECT, $view)) {
                    $reasons[] = ['reason' => 'redirect', 'via' => 'view'];
                }
            }

            $reasons = self::unique($reasons);

            if ($reasons === []) {
                continue;
            }

            [$count, $sample] = $this->documentsOf((int) $row->id);
            $total += $count;
            $templates[] = [
                'id' => (int) $row->id,
                'name' => (string) ($row->templatename ?? ''),
                'reasons' => $reasons,
                'documents' => $count,
                'sample' => $sample,
            ];
        }

        $documents = $this->documentsWithUncached($redirecting, $chunks, array_column($templates, 'id'));

        return ['templates' => $templates, 'documents' => $documents, 'total' => $total + count($documents)];
    }

    /** Whether a scan result (also one stored earlier) lists a reason anywhere. */
    public static function found(?array $scan, string $reason): bool
    {
        foreach ([...($scan['templates'] ?? []), ...($scan['documents'] ?? [])] as $entry) {
            if (in_array($reason, array_column((array) ($entry['reasons'] ?? []), 'reason'), true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> names of snippets calling sendRedirect() */
    private function redirectingSnippets(): array
    {
        $names = [];

        foreach ($this->rows('site_snippets', ['name', 'snippet']) as $row) {
            if (preg_match(self::REDIRECT, (string) ($row->snippet ?? ''))) {
                $names[] = (string) $row->name;
            }
        }

        return $names;
    }

    /**
     * Reasons per chunk, inherited along chunk-in-chunk references until nothing changes.
     *
     * @param list<string> $redirecting
     * @return array<string, list<array{reason: string, via: string}>>
     */
    private function chunkReasons(array $redirecting): array
    {
        $sources = [];

        foreach ($this->rows('site_htmlsnippets', ['name', 'snippet']) as $row) {
            $sources[(string) $row->name] = (string) ($row->snippet ?? '');
        }

        $reasons = [];

        foreach ($sources as $name => $source) {
            $reasons[$name] = self::reasons($source, $redirecting, [], 'chunk:' . $name);
        }

        // Each pass adds at least one inherited reason or stops; bounded by the chunk count.
        for ($pass = 0; $pass <= count($sources); $pass++) {
            $changed = false;

            foreach ($sources as $name => $source) {
                $merged = self::unique([...$reasons[$name], ...self::inherited($source, $reasons)]);

                if (count($merged) !== count($reasons[$name])) {
                    $reasons[$name] = $merged;
                    $changed = true;
                }
            }

            if (!$changed) {
                break;
            }
        }

        return array_filter($reasons);
    }

    /**
     * @param list<string> $redirecting
     * @param array<string, list<array{reason: string, via: string}>> $chunks
     * @return list<array{reason: string, via: string}>
     */
    private static function reasons(string $source, array $redirecting, array $chunks, string $via): array
    {
        $found = [];

        if ($source === '') {
            return $found;
        }

        if (preg_match_all(self::UNCACHED, $source, $m)) {
            foreach (array_unique($m[1]) as $name) {
                $found[] = ['reason' => 'uncached', 'via' => $via . ' [!' . $name . '!]'];
            }
        }

        if (preg_match(self::CSRF, $source)) {
            $found[] = ['reason' => 'csrf', 'via' => $via];
        }

        if ($redirecting !== [] && preg_match_all(self::SNIPPET_CALL, $source, $m)) {
            foreach (array_intersect(array_unique($m[1]), $redirecting) as $name) {
                $found[] = ['reason' => 'redirect', 'via' => $via . ' ' . $name];
            }
        }

        return [...$found, ...self::inherited($source, $chunks)];
    }

    /**
     * Reasons of the chunks a source calls.
     *
     * @param array<string, list<array{reason: string, via: string}>> $chunks
     * @return list<array{reason: string, via: string}>
     */
    private static function inherited(string $source, array $chunks): array
    {
        if ($chunks === [] || !preg_match_all(self::CHUNK_CALL, $source, $m)) {
            return [];
        }

        $found = [];

        foreach (array_unique(array_filter([...$m[1], ...$m[2]])) as $name) {
            foreach ($chunks[$name] ?? [] as $reason) {
                $found[] = $reason;
            }
        }

        return $found;
    }

    /**
     * @param list<array{reason: string, via: string}> $reasons
     * @return list<array{reason: string, via: string}>
     */
    private static function unique(array $reasons): array
    {
        $seen = [];

        foreach ($reasons as $reason) {
            $seen[$reason['reason'] . '|' . $reason['via']] = $reason;
        }

        return array_values($seen);
    }

    /** @return array{int, list<array{id: int, title: string, url: ?string}>} */
    private function documentsOf(int $template): array
    {
        try {
            $query = $this->cacheable()->where('template', $template);
            $count = (clone $query)->count();
            $rows = $query->orderBy('id')->limit($this->sample)->get(['id', 'pagetitle']);
        } catch (\Throwable) {
            return [0, []];
        }

        return [$count, $rows->map(fn ($row) => $this->document($row))->all()];
    }

    /**
     * Documents whose own content calls `[!...!]` or a flagged chunk, outside the flagged templates.
     *
     * @param list<string> $redirecting
     * @param array<string, list<array{reason: string, via: string}>> $chunks
     * @param list<int> $flaggedTemplates
     * @return list<array{id: int, title: string, url: ?string, reasons: list<array{reason: string, via: string}>}>
     */
    private function documentsWithUncached(array $redirecting, array $chunks, array $flaggedTemplates): array
    {
        try {
            $rows = $this->cacheable()
                ->where(static function ($q) {
                    $q->where('content', 'like', '%[!%')->orWhere('content', 'like', '%{{%')->orWhere('content', 'like', '%[[%');
                })
                ->orderBy('id')
                ->limit(500)
                ->get(['id', 'pagetitle', 'template', 'content']);
        } catch (\Throwable) {
            return [];
        }

        $found = [];

        foreach ($rows as $row) {
            if (in_array((int) $row->template, $flaggedTemplates, true)) {
                continue;
            }

            $reasons = self::unique(self::reasons((string) $row->content, $redirecting, $chunks, 'content'));

            if ($reasons !== []) {
                $found[] = $this->document($row) + ['reasons' => $reasons];
            }

            if (count($found) >= $this->sample * 5) {
                break;
            }
        }

        return $found;
    }

    private function cacheable()
    {
        return DB::table('site_content')
            ->where('published', 1)
            ->where('deleted', 0)
            ->where('cacheable', 1)
            ->where('contentType', 'text/html');
    }

    /** @return array{id: int, title: string, url: ?string} */
    private function document(object $row): array
    {
        $url = (new UrlBuilder())->forDocument((int) $row->id);

        return [
            'id' => (int) $row->id,
            'title' => (string) ($row->pagetitle ?? ''),
            'url' => $url !== null ? ((string) parse_url($url, PHP_URL_PATH) ?: '/') : null,
        ];
    }

    /** @return iterable<object> */
    private function rows(string $table, array $columns): iterable
    {
        try {
            return DB::table($table)->get($columns);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * The Blade source the CMS would render for a template: `tpl-<id>`, then the alias, through
     * the view factory (so its paths and extensions apply). '' when there is none.
     */
    private static function defaultViewSource(object $row): string
    {
        if (!function_exists('app')) {
            return '';
        }

        $view = app('view');
        $names = ['tpl-' . (int) $row->id];

        if ((string) ($row->templatealias ?? '') !== '') {
            $names[] = (string) $row->templatealias;
        }

        foreach ($names as $name) {
            if ($view->exists($name)) {
                $file = $view->getFinder()->find($name);

                return is_string($file) && is_file($file) ? (string) file_get_contents($file) : '';
            }
        }

        return '';
    }
}
