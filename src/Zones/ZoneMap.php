<?php

namespace Elcreator\aCloudflare\Zones;

use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\Config;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Which Cloudflare zone serves which host.
 *
 * The sites come from sMultisite when it is installed (one entry per `s_multisites.key`, its
 * hosts the row's `domain`), otherwise one entry per host of `EVO_SITE_HOSTNAMES`, otherwise the
 * host of the site URL. A single-zone site is the one-entry case, or just `default`.
 *
 * The zone ids are kept in a PHP file (default core/custom/config/aCloudflare/zones.php):
 *
 *   return ['default' => '<zone id>', 'zones' => ['<site key or host>' => '<zone id>']];
 *
 * Read with `require`, not `config()`, because the CMS compiles config into a cache.
 */
final class ZoneMap
{
    public const SMULTISITE = 'Seiger\sMultisite\sMultisite';

    /** @var array{default: string, zones: array<string, string>}|null */
    private ?array $stored = null;

    /**
     * @param string|null $file the zones file; null takes it from config
     * @param list<array{key: string, hosts: list<string>}>|null $sites discovered sites; null discovers them
     */
    public function __construct(private ?string $file = null, private ?array $sites = null)
    {
        $this->file ??= Config::zonesFile();
    }

    /** The container's instance when bound (tests, a site override), else the default map. */
    public static function make(): self
    {
        try {
            $container = Container::getInstance();

            if ($container->bound(self::class)) {
                return $container->make(self::class);
            }
        } catch (\Throwable) {
        }

        return new self();
    }

    public function file(): string
    {
        return (string) $this->file;
    }

    /**
     * Every known site with its hosts and zone id ('' when unmapped and no default).
     *
     * @return list<array{key: string, hosts: list<string>, zone_id: string}>
     */
    public function entries(): array
    {
        $stored = $this->stored();
        $entries = [];

        foreach ($this->sites() as $site) {
            $entries[] = [
                'key' => $site['key'],
                'hosts' => $site['hosts'],
                'zone_id' => $stored['zones'][$site['key']] ?? $stored['default'],
            ];
        }

        return $entries;
    }

    /** The zone id for a host (a URL works too), or null when nothing maps it. */
    public function zoneForHost(string $host): ?string
    {
        $host = self::host($host);
        $stored = $this->stored();

        if ($host === '') {
            return $stored['default'] !== '' ? $stored['default'] : null;
        }

        if (isset($stored['zones'][$host])) {
            return $stored['zones'][$host];
        }

        foreach ($this->entries() as $entry) {
            if (in_array($host, $entry['hosts'], true) || in_array(self::swapWww($host), $entry['hosts'], true)) {
                return $entry['zone_id'] !== '' ? $entry['zone_id'] : null;
            }
        }

        return $stored['default'] !== '' ? $stored['default'] : null;
    }

    /** The zone id of a site key (sMultisite key or host). */
    public function zoneForKey(string $key): ?string
    {
        $stored = $this->stored();
        $zone = $stored['zones'][$key] ?? $stored['default'];

        return $zone !== '' ? $zone : null;
    }

    /** @return list<string> distinct zone ids in use */
    public function zoneIds(): array
    {
        $stored = $this->stored();
        $ids = array_values($stored['zones']);

        if ($stored['default'] !== '') {
            $ids[] = $stored['default'];
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Replace the stored map. Keys are site keys or hosts; empty ids are dropped.
     *
     * @param array<string, string> $zones
     * @throws RuntimeException when the file cannot be written
     */
    public function save(array $zones, string $default = ''): void
    {
        $clean = [];

        foreach ($zones as $key => $zone) {
            $key = trim((string) $key);
            $zone = self::zoneId((string) $zone);

            if ($key !== '' && $zone !== '') {
                $clean[$key] = $zone;
            }
        }

        ksort($clean);
        $data = ['default' => self::zoneId($default), 'zones' => $clean];
        $php = "<?php\n\n// aCloudflare zone map, written by the package. Zone ids are not secret.\nreturn "
            . var_export($data, true) . ";\n";

        $file = $this->file();
        $dir = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create ' . $dir);
        }

        $temp = $dir . '/.zones-' . bin2hex(random_bytes(6)) . '.php';

        if (@file_put_contents($temp, $php, LOCK_EX) === false || !@rename($temp, $file)) {
            @unlink($temp);
            throw new RuntimeException('Cannot write ' . $file);
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }

        $this->stored = $data;
    }

    /** @return list<array{key: string, hosts: list<string>}> */
    public function sites(): array
    {
        return $this->sites ??= self::discover();
    }

    /**
     * sMultisite sites when it is installed and on, else the hosts of `EVO_SITE_HOSTNAMES`, else
     * the host of the site URL.
     *
     * @return list<array{key: string, hosts: list<string>}>
     */
    public static function discover(): array
    {
        $sites = self::multisiteSites();

        if ($sites !== null) {
            return $sites;
        }

        $hostnames = defined('EVO_SITE_HOSTNAMES') ? (string) constant('EVO_SITE_HOSTNAMES') : '';

        if (trim($hostnames) === '') {
            $hostnames = defined('EVO_SITE_URL') ? (string) constant('EVO_SITE_URL') : self::siteUrlSetting();
        }

        return self::fromHostnames($hostnames);
    }

    /**
     * One entry per host of a comma-separated list (URLs and ports are reduced to the host).
     *
     * @return list<array{key: string, hosts: list<string>}>
     */
    public static function fromHostnames(string $hostnames): array
    {
        $sites = [];

        foreach (explode(',', $hostnames) as $item) {
            $host = self::host($item);

            if ($host !== '' && !isset($sites[$host])) {
                $sites[$host] = ['key' => $host, 'hosts' => [$host]];
            }
        }

        return array_values($sites);
    }

    /**
     * Sites from `s_multisites` rows: the key and the domain. Inactive sites are not served.
     *
     * @param iterable<object|array> $rows
     * @return list<array{key: string, hosts: list<string>}>
     */
    public static function fromMultisiteRows(iterable $rows): array
    {
        $sites = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $key = trim((string) ($row['key'] ?? ''));
            $host = self::host((string) ($row['domain'] ?? ''));

            if ($key === '' || (isset($row['active']) && !(int) $row['active'])) {
                continue;
            }

            $sites[$key] = ['key' => $key, 'hosts' => $host !== '' ? [$host] : []];
        }

        return array_values($sites);
    }

    /**
     * null when sMultisite is absent, off or unreadable: the caller falls back to hostnames.
     *
     * @param string $class the class whose presence means sMultisite is installed
     * @return list<array{key: string, hosts: list<string>}>|null
     */
    public static function multisiteSites(string $class = self::SMULTISITE): ?array
    {
        try {
            if (!class_exists($class) || !Schema::hasTable('s_multisites')) {
                return null;
            }

            if (function_exists('evo') && !evo()->getConfig('check_sMultisite', false)) {
                return null;
            }

            $sites = self::fromMultisiteRows(DB::table('s_multisites')->get(['key', 'domain', 'active']));

            return $sites !== [] ? self::defaultHost($sites) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Document roots of the sMultisite sites: `resource` (the top document of a site; 0 = the
     * default site, whose pages sit at the top level) => its host. Null without sMultisite.
     *
     * @return array<int, string>|null
     */
    public static function multisiteRoots(string $class = self::SMULTISITE): ?array
    {
        $sites = self::multisiteSites($class);

        if ($sites === null) {
            return null;
        }

        $hosts = array_column(array_map(static fn ($site) => ['key' => $site['key'], 'host' => $site['hosts'][0] ?? ''], $sites), 'host', 'key');
        $roots = [];

        try {
            foreach (DB::table('s_multisites')->get(['key', 'resource', 'active']) as $row) {
                $row = (array) $row;
                $host = $hosts[trim((string) ($row['key'] ?? ''))] ?? '';

                if ($host !== '') {
                    $roots[(int) ($row['resource'] ?? 0)] = $host;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return $roots;
    }

    /**
     * The `default` row's domain is the host the migration ran under, possibly localhost: then
     * the site's own host list says better.
     *
     * @param list<array{key: string, hosts: list<string>}> $sites
     * @return list<array{key: string, hosts: list<string>}>
     */
    private static function defaultHost(array $sites): array
    {
        foreach ($sites as $i => $site) {
            $host = $site['hosts'][0] ?? '';

            if ($site['key'] !== 'default' || ($host !== '' && !UrlBuilder::isLocal($host))) {
                continue;
            }

            $hostnames = defined('EVO_SITE_HOSTNAMES') ? (string) constant('EVO_SITE_HOSTNAMES') : '';
            $candidates = [...array_column(self::fromHostnames($hostnames), 'key'), self::host(Config::purgeSiteUrl()), self::host(self::siteUrlSetting())];

            foreach ($candidates as $candidate) {
                if ($candidate !== '' && !UrlBuilder::isLocal($candidate)) {
                    $sites[$i]['hosts'] = [$candidate];
                    break;
                }
            }
        }

        return $sites;
    }

    private static function siteUrlSetting(): string
    {
        try {
            return function_exists('evo') ? (string) evo()->getConfig('site_url', '') : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /** Lowercase host without scheme, path, port or trailing dot. */
    public static function host(string $value): string
    {
        $value = strtolower(trim($value));

        if ($value === '') {
            return '';
        }

        $parsed = parse_url(str_contains($value, '://') ? $value : 'http://' . $value, PHP_URL_HOST);

        return rtrim(is_string($parsed) ? $parsed : '', '.');
    }

    private static function swapWww(string $host): string
    {
        return str_starts_with($host, 'www.') ? substr($host, 4) : 'www.' . $host;
    }

    /** Cloudflare zone ids are 32 hex characters; anything else is dropped. */
    private static function zoneId(string $zone): string
    {
        $zone = strtolower(trim($zone));

        return preg_match('/^[a-f0-9]{32}$/', $zone) ? $zone : '';
    }

    /**
     * The map as written (explicit ids only, no inherited default), for an editor that must not
     * pin the default into every site.
     *
     * @return array{default: string, zones: array<string, string>}
     */
    public function stored(): array
    {
        if ($this->stored !== null) {
            return $this->stored;
        }

        $data = [];
        $file = $this->file();

        if ($file !== '' && is_file($file)) {
            try {
                $data = require $file;
            } catch (\Throwable) {
                $data = [];
            }
        }

        $data = is_array($data) ? $data : [];
        $zones = [];

        foreach ((array) ($data['zones'] ?? []) as $key => $zone) {
            $zone = self::zoneId((string) $zone);

            if ($zone !== '') {
                $zones[(string) $key] = $zone;
            }
        }

        return $this->stored = ['default' => self::zoneId((string) ($data['default'] ?? '')), 'zones' => $zones];
    }
}
