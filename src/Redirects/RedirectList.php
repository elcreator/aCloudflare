<?php

namespace Elcreator\aCloudflare\Redirects;

use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Support\Facades\DB;

/**
 * The package's own redirect list (`acf_redirects`): entries added in the manager, accepted 404
 * suggestions (without sSeo) and the 301 log of documents whose address changed.
 *
 * One row per (host, old path), enforced here (an index over a 1024-character column does not
 * fit MySQL's key length). Old paths and targets are validated by {@see Sources}, so nothing
 * stored can break out of a rule expression.
 */
final class RedirectList
{
    public const TABLE = 'acf_redirects';

    public const SOURCES = ['manual', 'move', 'suggestion'];

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        try {
            $rows = DB::table(self::TABLE)->orderBy('id')->get();
        } catch (\Throwable) {
            return [];
        }

        return $rows->map(static fn ($row) => [
            'id' => (int) $row->id,
            'host' => (string) $row->host,
            'old_path' => (string) $row->old_path,
            'target' => (string) $row->target,
            'status' => (int) $row->status,
            'source' => (string) $row->source,
            'document_id' => $row->document_id !== null ? (int) $row->document_id : null,
            'enabled' => (bool) $row->enabled,
            'updated_at' => $row->updated_at !== null ? (string) $row->updated_at : null,
        ])->all();
    }

    /**
     * Add or replace the redirect of an old address. Inputs must already be validated.
     *
     * @return int the row id
     */
    public static function put(string $host, string $oldPath, string $target, int $status, string $source, ?int $documentId = null): int
    {
        $host = ZoneMap::host($host);
        $now = date('Y-m-d H:i:s');
        $values = ['target' => $target, 'status' => $status, 'source' => $source, 'document_id' => $documentId, 'enabled' => true, 'updated_at' => $now];
        $existing = DB::table(self::TABLE)->where('host', $host)->where('old_path', $oldPath)->value('id');

        if ($existing !== null) {
            DB::table(self::TABLE)->where('id', $existing)->update($values);

            return (int) $existing;
        }

        return (int) DB::table(self::TABLE)->insertGetId(['host' => $host, 'old_path' => $oldPath, 'created_at' => $now] + $values);
    }

    public static function delete(int $id): bool
    {
        return DB::table(self::TABLE)->where('id', $id)->delete() > 0;
    }

    /**
     * Log a document's address change as a 301 from its old URL to the document itself.
     *
     * The target is the tag `[~id~]`, resolved to the document's URL whenever the rules are built:
     * during the save the CMS still builds the old URL, and a later move needs no update. Entries
     * that pointed at the old URL are repointed at the document, so no chain is left; an entry that
     * resolves to its own address after a move back is skipped as a loop when rules are built.
     *
     * @param string $oldUrl absolute URL before the change
     */
    public static function recordMove(string $oldUrl, int $documentId): bool
    {
        $old = Sources::oldAddress($oldUrl);

        if ($old === null || $documentId <= 0) {
            return false;
        }

        $tag = '[~' . $documentId . '~]';

        foreach (DB::table(self::TABLE)->get(['id', 'target']) as $row) {
            if (self::sameUrl((string) $row->target, $oldUrl)) {
                DB::table(self::TABLE)->where('id', $row->id)->update(['target' => $tag, 'updated_at' => date('Y-m-d H:i:s')]);
            }
        }

        self::put(UrlBuilder::isLocal($old['host']) ? '' : $old['host'], $old['path'], $tag, 301, 'move', $documentId);

        return true;
    }

    /** Same address, ignoring the scheme and a trailing difference in `www.`. */
    private static function sameUrl(string $a, string $b): bool
    {
        $a = Sources::oldAddress($a);
        $b = Sources::oldAddress($b);

        if ($a === null || $b === null || $a['path'] !== $b['path']) {
            return false;
        }

        $strip = static fn (string $h) => str_starts_with($h, 'www.') ? substr($h, 4) : $h;

        return $a['host'] === '' || $b['host'] === '' || $strip($a['host']) === $strip($b['host']);
    }
}
