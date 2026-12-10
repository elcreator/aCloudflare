# aCloudflare

> Draft. The package is being built; this file describes where it is heading and what works today.

Connect an **Evolution CMS 3.5+** site to Cloudflare with what the **Free plan** offers. The idea in one line:
*"APO for Evo"*. A cache rule caches HTML at the edge, and the site purges exactly the pages a save changed.

## Status

The package installs; purging works on document saves and from the command line (below), and the real visitor IP
can be taken from Cloudflare (below). Also:

- the database tables (`acf_purge_jobs`, `acf_ip_actions`, `acf_state`) and the permissions `acloudflare` and
  `acloudflare_manage` (granted to administrators);
- a placeholder **Cloudflare** module in the manager;
- the background queue (the CMS task worker, or sTask when installed).

Cache rules, a settings doctor, analytics and security tools come next.

## Requirements

- PHP 8.3+
- Evolution CMS 3.5.2+

Optional: `seiger/smultisite` (one zone per site), `seiger/stask` (alternative queue), `evolution-cms/emcp` (tools for
AI agents). aCloudflare works without any of them.

## Install

```sh
cd core
php artisan package:installrequire elcreator/acloudflare "*"
php artisan migrate
```

## Configuration

Defaults are in `config/aCloudflare.php`. Override them in `core/custom/config/cms/settings/aCloudflare.php`. The
override replaces whole top-level keys, so repeat every key of a section you change.

The Cloudflare API token is **never** stored in the database. It is read from `core/custom/.env`
(`CLOUDFLARE_API_TOKEN`) or from a file outside the web root. Use a scoped API token, never the Global API Key.

## Background jobs

Purges caused by a save run right after the response. Retries and long jobs go to a queue. Keep one of these running:

- `php core/artisan system:task-worker` (the CMS task queue, the default), or
- `php core/artisan stask:worker` when sTask is installed,

plus the scheduler cron line `* * * * * cd /path/to/core && php artisan schedule:run`.

## Purge from the command line

```sh
php artisan cloudflare:purge --url=/news/ --url=https://example.com/feed.xml
php artisan cloudflare:purge --doc=12
php artisan cloudflare:purge --all            # every mapped zone; add --host=shop.example.com for one
php artisan cloudflare:status                 # token, zone map, queue, recent purges (--check probes the token)
```

A console process has no request, so its `EVO_SITE_URL` is `http://localhost/` or the first `EVO_SITE_HOSTNAMES` host
over plain http. Set `purge.site_url` (e.g. `https://example.com/`) in the config override so paths become the real
URLs. URLs on `localhost` are never sent; the event log says so.

Other packages can add URLs to every purge by listening to the string event `aCloudflare.CollectPurgeUrls`
(`{reason, document_id?, urls}`; return more URLs), and learn about finished purges from `aCloudflare.Purged`
(`{host, urls, all, reason, at}`).

## HTML cache rule

Cloudflare does not cache HTML by default. aCloudflare adds a cache rule (Rulesets API, phase
`http_request_cache_settings`; token permission *Zone -> Cache Rules -> Edit*) that caches anonymous `GET` requests on
the site's own hosts with an edge TTL (`rules.edge_ttl`), overriding the core's `Cache-Control: private`, while browsers
are told not to cache so a purge reaches visitors at once.

```sh
php artisan cloudflare:rules              # preview the rule per zone (no API call)
php artisan cloudflare:rules --apply      # create or update it (--queue to run it from the queue)
php artisan cloudflare:rules --remove     # delete it
```

The same is on the module's Rules tab, and available to AI agents as `cloudflare.rules.sync` (eMCP). The rule carries
the ref `acloudflare_html`; only that rule (and the optional static file rule `acloudflare_static`, `rules.static`) is
ever changed. Rules you made in the dashboard are left alone.

Requests are never cached when they hit `/manager`, `/install`, carry a session cookie (`evo_session`, the legacy
session name, `modx_remember_manager`) or `utm_*` / `gclid` (`rules.bypass_marketing`), go to a published document that
is not `text/html` or has `cacheable = 0`, match an endpoint of an installed package (sCommerce, aSocial, sMultisite,
aMount, sApi, eMCP, aFina, aVoucher), or match the list on the Rules tab. Other packages add their own exclusions by
listening to the string event `aCloudflare.CollectBypass` (`{zone, hosts}`) and returning
`{paths: [], cookies: [], query_params: [], source: 'name'}`; a path ending in `*` is a prefix.

## Real visitor IP behind Cloudflare

Without access to nginx or Apache, aCloudflare can take the visitor's IP from `CF-Connecting-IP` and the scheme from
`CF-Visitor`, from PHP, before the CMS computes its URLs and session cookie. The headers are trusted only when the
connection comes from a Cloudflare address, so they cannot be spoofed on an origin reachable directly. Server-level
`real_ip` can stay on as well; then there is nothing left to change.

It is off until `core/custom/config/aCloudflare/realip.php` contains `<?php return ['enabled' => true];`. Cloudflare's
ranges ship with the package and are refreshed daily by `php artisan cloudflare:ips` through the scheduler.

Under FrankenPHP worker mode Composer's early hook runs once per worker. Add this at the start of each request (e.g.
in the root `config.php`):

```php
if (class_exists(\Elcreator\aCloudflare\Support\EdgeEnvironment::class)) {
    \Elcreator\aCloudflare\Support\EdgeEnvironment::boot();
}
```

## Edge blocking for other packages (aAnalytics)

aCloudflare binds `acloudflare.edge` in the container (contract version 1): `isProxiedRequest()`,
`htmlEdgeCached(?host)`, `visitorCountry()` (`CF-IPCountry`), `canBlock()`, `blockIp(ip, mode, note, ttl)`,
`unblockIp(ip)` and `edgeStats(...)`. Callers check `app()->bound('acloudflare.edge')` and `contractVersion()` first.

Blocks and challenges are Cloudflare IP Access Rules (token permission *Zone -> Firewall Services -> Edit*), one per
mapped zone, with an expiry kept locally: `php artisan cloudflare:expire` runs every five minutes from the scheduler
and deletes the rules that are due.

Nothing is blocked automatically until `security.auto_respond` is `challenge` or `block`. Until then threats reported
by aAnalytics (`aAnalytics.ThreatDetected`) are only listed as suggestions. Cloudflare's own ranges, private
addresses, the server's own addresses, `security.allowlist` and verified search engine crawlers are never blocked, and
every automatic rule expires (`security.default_ttl`, at most `security.max_ttl`). Each placed or lifted rule fires
`aCloudflare.IpActioned` (`{ip, mode, ttl, note, source}`; `mode` is `unblock` when a rule is lifted).

## Turnstile

[Cloudflare Turnstile](https://developers.cloudflare.com/turnstile/) (free, no picture puzzles) protects the manager
login once a site key and a secret key exist. Without keys nothing changes. Create a widget in the Cloudflare
dashboard, then either put the keys in `core/custom/.env`:

```env
CLOUDFLARE_TURNSTILE_SITE_KEY=0x4AAAA...
CLOUDFLARE_TURNSTILE_SECRET_KEY=0x4AAAA...
```

or set `turnstile.keys_file` to a path outside the web root and save them from the module's Security tab. They are
never stored in the database. `turnstile.test_keys` (`pass`, `fail`, `challenge`) uses Cloudflare's dummy keys for
CI and demos.

The manager login check is a login pipe added to `cms.auth.pipeline.login`. When Cloudflare cannot be reached,
`turnstile.fail_open` (on by default) lets the login through and writes a log line, so a Cloudflare outage cannot
lock you out of the manager. With Turnstile on, turn off the core image captcha (`use_captcha`). The doctor reminds
you.

Other forms: put the widget in the form, then check it on the server.

- Widget: ``[[cfTurnstile? &action=`contact`]]``, Blade `@turnstile('contact')`, or `{turnstile}` with aLatteX.
- FormLister: `'cf-turnstile-response' => ['custom' => ['function' => '\Elcreator\aCloudflare\Security\FormListerRule::validate', 'message' => '...']]`.
- aSocial: `turnstile.forms.asocial = true` checks its password sign-in form. Social callbacks are never checked.
- sCommerce: `turnstile.forms.scommerce = true` adds a rule to checkout and quick order through
  `sCommerce.CheckoutValidationRules`.

## Images (cfImage)

`cfImage` prints an `<img>` that loads through Cloudflare Image Transformations
(`/cdn-cgi/image/width=…,quality=…,format=auto,onerror=redirect/<path>`). It adds a `srcset` for `images.widths`
(never wider than the file), `width`/`height` read once from the file, `loading="lazy"` and `decoding="async"`.

- Snippet: ``[[cfImage? &src=`assets/images/card.png` &w=`600` &alt=`Card`]]`` (`&tag=`0`` prints only the URL).
- Blade: `@cfImage('assets/images/card.png', ['w' => 600, 'alt' => $title])`.
- aLatteX: `{cfImage 'assets/images/card.png', w: 600}`, or `{cfImageUrl('…', [w: 600])}` for the URL alone.
- PHP: `\Elcreator\aCloudflare\Images\CfImage::render($src, ['w' => 600])`, or `CfImage::make()->url()` / `->attributes()`.
- DocLister: `&prepare=`\Elcreator\aCloudflare\Images\CfImage::prepare`` `&cfImageFields=`image`` `&cfImageWidth=`600``
  adds `[+image.cfImage+]` and `[+image.cfImageUrl+]`.
- sGallery: `CfImage::gallery($item, ['w' => 600])` wraps `$item->src`.

With `images.transformations = auto`, URLs are transformed only for a host whose zone the settings doctor saw with
Transformations on. Otherwise the helper prints the original URL, or with `images.fallback = webp` a local WebP
thumbnail made once by the core's phpThumb. The template stays the same either way. The doctor estimates monthly
unique transformations (images × widths) against the Free quota (`images.free_quota`).

## Origin hardening kit

`php artisan cloudflare:server --nginx | --apache | --firewall[=nftables|ufw|iptables] | --aop` prints server
config: the nginx `real_ip` list with a `default_server` that rejects unknown names, Apache `mod_remoteip`, firewall
rules that allow ports 80/443 only from Cloudflare (with a refresh script and a systemd timer), and Authenticated
Origin Pulls. Nothing is applied for you: run what you need as root. The doctor links each finding to the snippet
that fixes it and reports the origin certificate (Cloudflare Origin CA or public, expiry, host, SSL mode).

## License

GPL-3.0-or-later. See [LICENSE](LICENSE).
