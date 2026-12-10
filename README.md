# aCloudflare

Connect an **Evolution CMS 3.5+** site to Cloudflare with what the **Free plan** offers. The idea in one line:
*"APO for Evo"*. A cache rule caches HTML at the edge, and the site purges exactly the pages a save changed.

What it does:

- **Edge HTML cache + precise purge**: a cache rule for anonymous HTML; saves, moves, publishing and layout changes
  purge exactly the affected URLs (parents, listings, old URLs), right after the response.
- **Real visitor IP** from `CF-Connecting-IP`, believed only from Cloudflare's own addresses.
- **Settings doctor**: zone settings vs recommendations with one-click fixes, a template scan for pages that must not
  be edge-cached, origin checks (certificate, redirects, headers) and server snippets.
- **Edge analytics** (dashboard widget and a module tab), **Turnstile** for the manager login and forms,
  **WAF templates** (manager allowlist, probe blocking, login rate limit), a **panic button** ("I'm Under Attack" with
  automatic revert), security switches, **IP blocking** for aAnalytics, **edge redirects** (Single Redirects) and
  **cfImage** (Image Transformations with a local fallback).

Everything lives in the **Cloudflare** module of the manager (tabs: Overview, Cache rules, Doctor, Security,
Analytics, Redirects) and in `php artisan cloudflare:*` commands.

## Requirements

- PHP 8.3+
- Evolution CMS 3.5.2+
- A Cloudflare zone on any plan (Free is the target), with the site's DNS records proxied (orange cloud).

Optional: `seiger/smultisite` (one zone per site), `seiger/stask` (alternative queue), `evolution-cms/emcp` (tools for
AI agents), aAnalytics (threat reports, human page views, 404 report), sSeo (redirects). aCloudflare works without any
of them; every integration is detected at run time.

## Install

```sh
cd core
php artisan package:installrequire elcreator/acloudflare "*"
php artisan migrate
```

This creates the tables `acf_purge_jobs`, `acf_ip_actions`, `acf_state`, `acf_redirects` and the permissions
`acloudflare` (use the module) and `acloudflare_manage` (change anything), granted to administrators.

Then, in the module:

1. **Overview -> Connection**: give the token (below) and check it. The page lists what the token can do.
2. **Overview -> Zones**: map each site (or the whole install) to its zone id (*Overview* of the zone in the
   Cloudflare dashboard, right column). sMultisite sites, `EVO_SITE_HOSTNAMES` hosts or the site URL host are listed.
3. **Cache rules**: preview and apply the HTML cache rule.
4. **Doctor**: run it and apply the fixes you agree with.
5. Behind Cloudflare without server-level `real_ip`: turn on the real visitor IP (Overview, *What the site sees*).

## Configuration

Defaults are in `config/aCloudflare.php`. Override them in `core/custom/config/cms/settings/aCloudflare.php`. The
override replaces whole top-level keys, so repeat every key of a section you change.

## API token and permissions

The token is **never** stored in the database. It is read from `CLOUDFLARE_API_TOKEN` in `core/custom/.env`, or from a
file outside the web root (`token.file`; the Overview tab writes that file, mode 600). Create a scoped **API token**
(*My Profile -> API Tokens -> Create Token -> Custom*), never the Global API Key, limited to the site's zones. Grant
only what the features you use need:

| Feature | Token permission (*Zone* level) |
| --- | --- |
| Zone list, zone check | Zone -> Zone -> Read |
| Purge on save, manual purge | Zone -> Cache Purge -> Purge |
| HTML cache rule | Zone -> Cache Rules -> Edit |
| Settings doctor (fixes, panic button, switches) | Zone -> Zone Settings -> Edit (Read for a report without fixes) |
| WAF templates, login rate limit | Zone -> Zone WAF -> Edit |
| IP blocking (aAnalytics, Security tab) | Zone -> Firewall Services -> Edit |
| Edge analytics, widget | Zone -> Analytics -> Read |
| Edge redirects | Zone -> Single Redirect -> Edit |
| Web Analytics (RUM) toggle | Account -> Account Settings -> Edit (not probed) |

The token check verifies the token and probes each permission without changing anything (the purge probe sends an
empty file list, which Cloudflare refuses as invalid). A missing permission hides or disables its feature only.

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
over plain http. Set `purge.site_url` (e.g. `https://example.com/`) in the config override so paths, and full URLs the
CMS built on a loopback host, become the real URLs. Without it URLs on `localhost` are never sent; the event log says
so.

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

The same is on the module's Cache rules tab, and available to AI agents as `cloudflare.rules.sync` (eMCP). The rule carries
the ref `acloudflare_html`; only that rule (and the optional static file rule `acloudflare_static`, `rules.static`) is
ever changed. Rules you made in the dashboard are left alone.

Requests are never cached when they hit `/manager`, `/install`, carry a session cookie (`evo_session`, the legacy
session name, `modx_remember_manager`) or `utm_*` / `gclid` (`rules.bypass_marketing`), go to a published document that
is not `text/html` or has `cacheable = 0`, match an endpoint of an installed package (sCommerce, aSocial, sMultisite,
aMount, sApi, eMCP, aFina, aVoucher), or match the list on the Cache rules tab. Other packages add their own exclusions by
listening to the string event `aCloudflare.CollectBypass` (`{zone, hosts}`) and returning
`{paths: [], cookies: [], query_params: [], source: 'name'}`; a path ending in `*` is a prefix.

## Real visitor IP behind Cloudflare

Without access to nginx or Apache, aCloudflare can take the visitor's IP from `CF-Connecting-IP` and the scheme from
`CF-Visitor`, from PHP, before the CMS computes its URLs and session cookie. The headers are trusted only when the
connection comes from a Cloudflare address, so they cannot be spoofed on an origin reachable directly. Server-level
`real_ip` can stay on as well; then there is nothing left to change.

It is off until it is turned on in the module (Overview), which writes `core/custom/config/aCloudflare/realip.php`
(`<?php return ['enabled' => true];`). Cloudflare's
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

## Settings doctor

The Doctor tab (and `php artisan cloudflare:doctor [--fix=<key> --zone=<id>]`) compares the zone's settings with what
suits an Evo site (SSL Full/Strict, Always Use HTTPS, minimum TLS, HTTP/3, 0-RTT, Early Hints, Brotli, browser cache
TTL "respect origin", Rocket Loader off, Smart Tiered Cache, ...). Reading sends GETs only; nothing changes until you
press a fix. SSL moves one step at a time (Flexible -> Full -> Strict; Strict needs a valid origin certificate).

It also scans templates, chunks and documents for things that break an edge-cached page (`[!uncached!]` calls, CSRF
tokens, snippets that redirect), checks the origin (http -> https redirect, `Set-Cookie` on anonymous pages, mixed
content, the origin certificate, real IP, worker mode) and links each finding to a server snippet.

## Edge redirects

The Redirects tab turns redirects into Cloudflare Single Redirects, so they are answered at the edge: the package's own
list, sSeo's `s_redirects`, URLs of moved documents (logged automatically) and published weblinks.
`php artisan cloudflare:redirects --preview | --apply [--queue] | --remove`. When the zone's rule quota is reached,
the list is cut by priority and the page says so. 404 suggestions come from aAnalytics when it is installed.

## Integrations

All soft: detected with `class_exists` / table checks, never required.

- **sMultisite**: one zone per site, purge URLs built per domain.
- **sTask**: runs the package's jobs instead of the CMS task worker (`queue.driver`).
- **eMCP**: tools `cloudflare.status`, `cloudflare.purge`, `cloudflare.rules.sync` and, when eMCP has destructive
  tools, `cloudflare.under_attack`.
- **sCommerce**: product/category saves purge their pages; checkout can require Turnstile.
- **sSeo**: redirects go to the edge; a changed URL purges the old one.
- **aDataForSeo**, **aIMage**: their changes purge the affected pages (event names are proposals upstream).
- **aSocial**, **FormLister**, **aLatteX**, **sGallery**, **DocLister**: Turnstile and cfImage entry points.
- Cache rule exclusions for sCommerce, aSocial, sMultisite, aMount, sApi, eMCP, aFina and aVoucher endpoints.

## Contract with aAnalytics

aCloudflare binds `acloudflare.edge` (contract version 1, see *Edge blocking* above) and listens to the string events
`aAnalytics.ThreatDetected` (`{ip, recommended: block|challenge|observe, score, kinds, ttl}`; `observe` is ignored)
and `aAnalytics.ThreatCleared` (`{ip}`). It reads, when bound, `aanalytics.signals` for `humanPageviews`, `actorScore` (verified bots are never
blocked), `vitalsSummary` and `notFoundReport`. It fires `aCloudflare.IpActioned`, `aCloudflare.Purged` and
`aCloudflare.UnderAttack`. `edgeStats($from, $to, ?$host)` answers zone-wide edge figures (`requests`, `cached_requests`,
`uncached_requests`, `bytes`, `cached_bytes`, `threats`, `page_views`, `cache_ratio`, `bandwidth_ratio`, hourly up to
72 h, else daily) from the GraphQL Analytics API; on the front end it answers from the cache only (null on a miss).

## Free plan limits

The package is built for the Free plan and never assumes a higher one. What that means:

- Purge by URL only (no tags, prefixes or hosts); about 30 URLs per call. Larger purges fall back to Purge Everything.
- A handful of cache, custom (WAF) and redirect rules per zone, one rate-limiting rule with a fixed 10 s period; no
  regex (`matches`) in expressions. Limits are learned from Cloudflare's own errors, never hardcoded.
- Analytics cover short ranges (adaptive datasets: about one day of paths); no Logpush.
- Image Transformations have a monthly free quota (`images.free_quota`, estimated, not read from the API).
- No APO, no Cache Reserve, no Bulk Redirects without account permissions.

Names of some endpoints and fields could not be checked against a live zone and are marked UNVERIFIED in the code.

## Demo and CI

`ci/` builds a real Evolution CMS with this plugin (see `ci/README.md`). With Docker:

```sh
ci/demo.sh                                          # CMS on http://localhost:8081, seeded, simulated Cloudflare
docker compose -f ci/compose.yaml run --rm test     # unit suite inside a real CMS build
docker compose -f ci/compose.yaml run --rm build    # installed zip + smoke test
```

`php artisan cloudflare:demo --seed` turns a **throwaway** site into the demo: it switches the API to the in-process
simulator (`api.fake_api`), saves a dummy token, maps the simulator's zone, pins `purge.site_url`, turns the real-IP
override on and writes sample purges, IP rules and suggestions. It refuses a site with a real token unless `--force`.

## License

GPL-3.0-or-later. See [LICENSE](LICENSE).
