<?php

namespace Elcreator\aCloudflare\Integrations;

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Purge\DocumentTree;
use Elcreator\aCloudflare\Purge\PurgeCollector;
use Elcreator\aCloudflare\Support\Lang;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Schema;

/**
 * A soft adapter for another package: its class name is a string, its tables are checked with
 * `Schema::hasTable`, and nothing is autoloaded or required.
 *
 * Listeners are registered on every request (cheap); `available()` is asked lazily, the first
 * time one of the package's events actually fires, so a front-end request never pays for it.
 */
abstract class Integration
{
    private ?bool $available = null;

    /**
     * @param string|null $class the class that proves the package is installed (tests pass a stand-in)
     */
    public function __construct(
        protected ?string $class = null,
        protected ?DocumentTree $tree = null,
        protected ?PurgeCollector $collector = null,
    ) {
    }

    /** The detected package's class, as a string so nothing autoloads it. */
    abstract protected function detectClass(): string;

    /** @return list<string> tables that must exist besides the class */
    protected function tables(): array
    {
        return [];
    }

    abstract public function register(Dispatcher $events): void;

    public function available(): bool
    {
        if ($this->available === null) {
            try {
                $ok = class_exists($this->class ?? $this->detectClass());

                foreach ($ok ? $this->tables() : [] as $table) {
                    $ok = $ok && Schema::hasTable($table);
                }

                $this->available = $ok;
            } catch (\Throwable) {
                $this->available = false;
            }
        }

        return $this->available;
    }

    /** Listen to `$event` and run `$handler` only when the package is there, fail-soft. */
    protected function on(Dispatcher $events, string $event, callable $handler): void
    {
        $events->listen($event, function (...$args) use ($handler, $event): void {
            try {
                if ($this->available()) {
                    $handler(...$args);
                }
            } catch (\Throwable $e) {
                try {
                    evo()->logEvent(0, 2, Lang::get('listener_failed', ['method' => $event, 'error' => $e->getMessage()]), Client::LOG_SOURCE);
                } catch (\Throwable) {
                    // Nothing left to tell.
                }
            }
        });
    }

    protected function tree(): DocumentTree
    {
        return $this->tree ??= new DocumentTree();
    }

    protected function collector(): PurgeCollector
    {
        return $this->collector ?? PurgeCollector::instance();
    }

    /** A field of an array or an object (Eloquent attributes included), else null. */
    protected static function field(mixed $source, string $key): mixed
    {
        if (is_array($source)) {
            return $source[$key] ?? null;
        }

        if (is_object($source)) {
            try {
                return $source->{$key} ?? null;
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * Strings found in a value: a string, a list of strings, nested lists.
     *
     * @return list<string>
     */
    protected static function strings(mixed $value): array
    {
        $found = [];

        if (is_object($value) && method_exists($value, 'toArray')) {
            $value = $value->toArray();
        }

        if (is_string($value) && trim($value) !== '') {
            return [trim($value)];
        }

        if (is_array($value)) {
            array_walk_recursive($value, static function ($item) use (&$found): void {
                if (is_string($item) && trim($item) !== '') {
                    $found[] = trim($item);
                }
            });
        }

        return $found;
    }

    /**
     * Document ids found in a value: an int, numeric strings, lists, models or arrays with `id`.
     *
     * @return list<int>
     */
    protected static function ids(mixed $value): array
    {
        if (is_object($value) && !is_iterable($value)) {
            $value = self::field($value, 'id');
        }

        if (is_numeric($value)) {
            return (int) $value > 0 ? [(int) $value] : [];
        }

        if (!is_iterable($value)) {
            return [];
        }

        $ids = [];

        foreach ($value as $item) {
            $ids = [...$ids, ...(is_numeric($item) ? self::ids($item) : self::ids(self::field($item, 'id')))];
        }

        return array_values(array_unique($ids));
    }
}
