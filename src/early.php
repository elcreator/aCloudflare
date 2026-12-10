<?php

/**
 * Loaded by Composer's `autoload.files`, before the CMS and any service provider exist.
 *
 * Reserved for what must happen that early (the real visitor IP from `CF-Connecting-IP` comes
 * here later). It may reference nothing from Illuminate or `evo()`, and runs once per process.
 */

if (defined('ACLOUDFLARE_EARLY_LOADED')) {
    return;
}

define('ACLOUDFLARE_EARLY_LOADED', true);
