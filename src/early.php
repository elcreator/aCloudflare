<?php

/**
 * Loaded by Composer's `autoload.files`, before the CMS and any service provider exist: before
 * `define.inc.php` computes the scheme and `EVO_SITE_URL`, and before the session starts.
 *
 * Sets the real visitor IP and scheme from Cloudflare's headers (see Support\EdgeEnvironment). It
 * may reference nothing from Illuminate or `evo()`, and runs once per process; under FrankenPHP
 * worker mode call `EdgeEnvironment::boot()` per request instead (README).
 */

if (defined('ACLOUDFLARE_EARLY_LOADED')) {
    return;
}

define('ACLOUDFLARE_EARLY_LOADED', true);

if (class_exists(\Elcreator\aCloudflare\Support\EdgeEnvironment::class)) {
    \Elcreator\aCloudflare\Support\EdgeEnvironment::boot();
}
