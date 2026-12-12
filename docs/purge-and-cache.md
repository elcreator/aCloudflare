# Purge and the HTML cache rule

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

With sLang, the document paths and the list on the Cache rules tab are excluded under every front-end language:
`/cart/` also excludes `/en/cart/`, following sLang's URL segments and whether the default language has a prefix.
Package endpoints and event answers are not language-routed and stay as given.
