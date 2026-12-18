<?php

/**
 * aCloudflare settings, merged under `cms.settings.aCloudflare`.
 *
 * Override in `core/custom/config/cms/settings/aCloudflare.php`. The merge replaces whole
 * top-level keys, so an override of `queue` must repeat every key of `queue` it wants to keep;
 * `Support\Config` falls back to the defaults below for anything missing.
 *
 * The Cloudflare API token is never stored here or in the database (see README).
 */
return [
    // Master switch: off leaves only migrations, translations and views registered.
    'enable' => true,

    'queue' => [
        // auto: sTask when installed, else the CMS task queue. system | stask force one.
        'driver' => 'auto',
    ],

    'limits' => [
        // How many aCloudflare tasks the CMS task worker may run side by side.
        'parallelism' => 2,
        // Seconds after which a picked task that stopped reporting counts as abandoned.
        'stale_after' => 900,
    ],

    'api' => [
        // Cloudflare API v4 root.
        'base_url' => 'https://api.cloudflare.com/client/v4',
        // Seconds; the site never waits on Cloudflare, so keep these short.
        'connect_timeout' => 5,
        'timeout' => 20,
        // Answer every call from Api\FakeCloudflare instead of the network (demo and CI).
        'fake_api' => false,
        // With fake_api: what the simulated token may do (null = everything). Names are
        // FakeCloudflare::ALL_PERMISSIONS; leave some out to see how the page asks for them.
        'fake_permissions' => null,
    ],

    'token' => [
        // Absolute path of the file holding the API token, outside the web root or under
        // core/custom/. Used when CLOUDFLARE_API_TOKEN is not set in core/custom/.env, and the only
        // place a token saved from the manager is written to (mode 600).
        // Empty: core/custom/acloudflare/.token.
        'file' => '',
        // Seconds a token check (verify + permission probes) stays cached in acf_state.
        'check_ttl' => 3600,
    ],

    'zones' => [
        // Host/site-key -> zone id map. Empty: core/custom/config/aCloudflare/zones.php.
        'file' => '',
    ],

    'purge' => [
        // Base for purge URLs built from paths, e.g. 'https://example.com/'; full URLs the CMS built on
        // localhost are moved onto it too. Empty: EVO_SITE_URL, which in a console process (artisan,
        // workers) is http://localhost/ or the first host over http (localhost URLs are never sent).
        'site_url' => '',
        // Seconds: a zone purged less than this long ago gets its next URLs queued and sent in one
        // merged call (by the next purge after the window, or the queue). 0 sends every flush at once.
        'window' => 3,
        // URLs per purge call until Cloudflare names its own limit in an error (then that is kept).
        'batch_size' => 30,
        // More batches than this for one zone in one go: Purge Everything instead.
        'max_batches' => 10,
        // Attempts (first send included) before a purge that keeps failing transiently gives up.
        'max_attempts' => 5,
        // A chunk, template, snippet, plugin, TV or module save may change every page.
        // purge: Purge Everything at once. ask: record it for the manager to confirm. off: nothing.
        'layout_change' => 'purge',
        // A file uploaded, saved, renamed, moved, copied, unzipped or deleted in either file manager, or
        // named by a plugin through the aCloudflare.FilesChanged event: its URL on every mapped host.
        'files' => true,
        // A changed sCommerce product purges its categories by prefix: the category with every facet
        // (/category/color=red/) and page (?page=2), which exact URLs cannot name. Free plans allow 5
        // prefix requests a minute; one request takes 100 prefixes.
        'prefixes' => true,
        // A changed document also purges every query string variant of its page and listings (?page=2,
        // ?sort=...) by prefix. auto: when Evo caches pages per GET parameters (cache_type 2); true; false.
        // Cloudflare keys its cache on the query string either way: a [!snippet!] may read $_GET.
        'query_variants' => 'auto',
        // Requests of 100 prefixes one purge may send before it purges everything instead.
        'prefix_requests' => 3,
    ],

    'security' => [
        // What the package may do on its own when aAnalytics reports a threat (or calls blockIp
        // through the acloudflare.edge binding). off: only list suggestions in the Security tab.
        // challenge: challenge at most (a recommended block becomes a challenge). block: either.
        'auto_respond' => 'off',
        // Seconds an automatic rule lives when the caller named no expiry, and the longest one allowed.
        'default_ttl' => 86400,
        'max_ttl' => 604800,
        // Addresses or CIDR ranges that are never blocked or challenged.
        'allowlist' => [],
        // The server's own public addresses, besides SERVER_ADDR and the host name's addresses.
        'server_ips' => [],
        // Refuse addresses whose reverse DNS is a verified search engine crawler (forward-confirmed).
        'verify_bots' => true,
        // "I'm Under Attack" from the manager / eMCP: default and longest duration in hours before
        // the automatic revert (run by cloudflare:expire, every five minutes).
        'panic_hours' => 6,
        'panic_max_hours' => 72,
        // Rate limiting rule for manager login POSTs (applied from the Security tab): requests per
        // period (seconds) per visitor, then blocked for timeout seconds.
        'login_rate' => [
            'requests' => 5,
            'period' => 10,
            'timeout' => 10,
        ],
    ],

    'rules' => [
        // Seconds the edge keeps a cached HTML page; content changes purge it sooner.
        'edge_ttl' => 7200,
        // Every hour (CMS scheduler), add exclusions that installed packages ask for and a live rule lacks.
        // Nothing else is changed without an Apply, and no rule is created.
        'auto_refresh' => true,
        // Do not edge-cache requests carrying utm_* or gclid: origin code that captures them
        // (sCommerce's sc_marketing cookie) never runs on a cache hit.
        'bypass_marketing' => true,
        // Documents with cacheable = 0 are not edge-cached: their pages send X-Acf-Cache: bypass and
        // Apply adds one Cache Response Rule that keeps Cloudflare from storing such responses.
        'uncached_header' => true,
        // Offer published documents that are not text/html (and, with uncached_header off, those with
        // cacheable = 0) as one-click exclusions, up to this many.
        'documents' => true,
        'documents_limit' => 200,
        // The rule's path part: 'deny' lists what is not cached, 'allow' lists every published page
        // that is cached (other paths are not), 'auto' sends whichever expression is shorter.
        'path_mode' => 'auto',
        // Listing pages is considered only up to this many published documents.
        'pages_limit' => 1500,
        // Longest expression sent; Cloudflare refuses longer ones (4096 in its documentation).
        'max_expression' => 4096,
        // A second rule giving static files an edge and browser TTL, for origins that send no Cache-Control.
        'static' => [
            'enabled' => false,
            'edge_ttl' => 2592000,
            'browser_ttl' => 86400,
            'extensions' => ['css', 'js', 'mjs', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'woff', 'woff2', 'ttf'],
        ],
    ],

    'redirects' => [
        // Published weblink documents become edge redirects (the core answers them with a 302).
        'weblinks' => true,
        'weblink_status' => 302,
        'weblinks_limit' => 500,
        // A document whose alias or parent changes gets a 301 from its old URL (package list).
        'log_moves' => true,
        // Keep ?query=... of the visitor on the target.
        'preserve_query' => true,
        // aAnalytics 404 hits of this many days are offered as suggestions.
        'suggestion_days' => 30,
    ],

    'analytics' => [
        // Seconds GraphQL Analytics figures are kept before the next fetch (manager visits refresh
        // them after the response; the page never waits on Cloudflare).
        'cache_ttl' => 900,
        // The edge traffic widget on the manager home page (needs the token's Analytics permission).
        'widget' => true,
        // Path/cache-status rows read for the cache hit ratio by path group, busiest first.
        'path_rows' => 1000,
    ],

    'turnstile' => [
        // Cloudflare Turnstile on the manager login (and the opt-in forms below). Needs a site key
        // and a secret: CLOUDFLARE_TURNSTILE_SITE_KEY / CLOUDFLARE_TURNSTILE_SECRET_KEY in
        // core/custom/.env, or saved from the Security tab. Without keys nothing changes.
        'enabled' => true,
        // Absolute path of the JSON file ({"site_key": ..., "secret_key": ...}) written mode 600 when
        // the keys are saved from the manager. Never the database.
        // Empty: core/custom/acloudflare/.turnstile.json.
        'keys_file' => '',
        // Use Cloudflare's dummy keys instead (CI and demos): pass | fail | challenge. '' = real keys.
        'test_keys' => '',
        // Let a login through when siteverify cannot be reached (network error, 5xx), with a log line,
        // so an outage at Cloudflare never locks the manager. A refused token is always refused.
        'fail_open' => true,
        // Seconds for the siteverify call.
        'timeout' => 5,
        // Widget theme: auto | light | dark.
        'theme' => 'auto',
        // Opt-in recipes: put [[cfTurnstile]] / @turnstile / {turnstile} into those forms first.
        // asocial: aSocial's password sign-in form (social callbacks are never checked).
        // scommerce: sCommerce checkout and quick order (rule via sCommerce.CheckoutValidationRules).
        'forms' => [
            'asocial' => false,
            'scommerce' => false,
        ],
    ],

    'images' => [
        // cfImage (snippet [[cfImage]], @cfImage, {cfImage}, Images\CfImage): /cdn-cgi/image URLs.
        // auto: only for a host whose zone the settings doctor saw with Image Transformations on.
        // on: always (the zone must have Transformations enabled). off: always the fallback.
        'transformations' => 'auto',
        // Without Transformations: original (the file as it is) | webp (a local WebP thumbnail
        // made once through the core's phpThumb, in assets/cache/images).
        'fallback' => 'original',
        // Widths offered in srcset (never above the file's own width). [] = no srcset.
        'widths' => [320, 640, 960, 1280, 1920],
        'quality' => 85,
        // sizes attribute when a srcset is printed and the call names none.
        'sizes' => '100vw',
        // Folders (relative to the site root) counted for the quota estimate in the doctor.
        'dirs' => ['assets/images', 'assets/galleries'],
        // Unique transformations per month included in the Free plan (check Cloudflare's docs).
        'free_quota' => 5000,
    ],

    'origin' => [
        // PEM file of the certificate the web server presents (readable by PHP). Empty: the doctor
        // asks the local web server (TLS handshake to 127.0.0.1:443 with the site's name).
        'certificate_file' => '',
        // Address the doctor connects to for that handshake.
        'tls_address' => '127.0.0.1:443',
    ],

    'mcp' => [
        // Offer tools to AI agents when eMCP is installed.
        'enabled' => true,
        // The eMCP server the tools join.
        'server' => 'content',
    ],
];
