<?php

namespace Elcreator\aCloudflare\Edge;

use Elcreator\aCloudflare\Rules\CacheRuleBuilder;
use Elcreator\aCloudflare\Support\Config;
use Illuminate\Support\Facades\DB;

/**
 * Marks a page whose document has `cacheable = 0` with `X-Acf-Cache: bypass`; the zone's response
 * rule ({@see CacheRuleBuilder::uncached()}) then keeps Cloudflare from storing it. The rule
 * expression does not grow with the number of such documents, and a flag change applies at once.
 *
 * The flag is read from the database: Evo sets `documentObject['cacheable']` to 0 while it renders
 * a view-file template. Pages a package renders over a document (sCommerce products carry
 * `type = product`) are not documents and get no header.
 */
final class UncachedHeader
{
    public const EVENT = 'evolution.OnWebPagePrerender';

    /**
     * @param (\Closure(): array<string, mixed>)|null $document test seam for evo()->documentObject
     * @param (\Closure(int): mixed)|null $flag test seam for the stored `cacheable` of a document
     * @param (\Closure(string): void)|null $send test seam for header()
     */
    public function __construct(
        private ?\Closure $document = null,
        private ?\Closure $flag = null,
        private ?\Closure $send = null,
    ) {
    }

    public function register($events): void
    {
        $events->listen(self::EVENT, function (): void {
            $this->handle();
        });
    }

    public function handle(): void
    {
        try {
            if (!Config::rulesUncachedHeader()) {
                return;
            }

            $document = $this->document !== null ? ($this->document)() : (function_exists('evo') ? evo()->documentObject : []);
            $flag = $this->flag ?? static fn (int $id) => DB::table('site_content')->where('id', $id)->value('cacheable');

            if (!self::wanted(is_array($document) ? $document : [], $flag)) {
                return;
            }

            $line = CacheRuleBuilder::UNCACHED_HEADER . ': ' . CacheRuleBuilder::UNCACHED_VALUE;

            if ($this->send !== null) {
                ($this->send)($line);
            } elseif (!headers_sent()) {
                header($line);
            }
        } catch (\Throwable) {
            // A page is never broken for a header.
        }
    }

    /** @param \Closure(int): mixed $flag */
    public static function wanted(array $document, \Closure $flag): bool
    {
        $id = (int) ($document['id'] ?? 0);

        if ($id <= 0 || (string) ($document['type'] ?? 'document') !== 'document') {
            return false;
        }

        $value = $flag($id);

        return $value !== null && (int) $value === 0;
    }
}
