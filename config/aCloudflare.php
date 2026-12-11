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
    ],

    'token' => [
        // Absolute path of a file outside the web root holding the API token. Used when
        // CLOUDFLARE_API_TOKEN is not set in core/custom/.env, and the only place a token saved
        // from the manager is written to (mode 600). Empty: saving from the manager is refused.
        'file' => '',
        // Seconds a token check (verify + permission probes) stays cached in acf_state.
        'check_ttl' => 3600,
    ],

    'zones' => [
        // Host/site-key -> zone id map. Empty: core/custom/config/aCloudflare/zones.php.
        'file' => '',
    ],

    'mcp' => [
        // Offer tools to AI agents when eMCP is installed.
        'enabled' => true,
    ],
];
