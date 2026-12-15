# Purge and the HTML cache rule

## Purge from the command line

```sh
php artisan cloudflare:purge --url=/news/ --url=https://example.com/feed.xml
php artisan cloudflare:purge --prefix=/water-filters/   # the category, its facets and ?page=... variants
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
(`{host, urls, prefixes, all, reason, at}`).

## Products, facets and pages

A changed sCommerce product (saved, duplicated, its stock changed) purges its own URL and the home page by URL, and its
categories with their ancestors **by prefix**. A prefix covers the category, every deeper path and every query string:
the facets sCommerce puts in the path (`/water-filters/brand=x;size=10/`), `?page=2`, `?sort=price`. Exact URLs cannot
name those.

- **Limits:** Cloudflare takes 100 prefixes a request. Free plans allow 5 prefix requests a minute, Pro 5 a second.
  The merge window (`purge.window`) folds a burst of product saves into one request. More than `purge.prefix_requests`
  requests (default 3) in one purge: the zone is purged whole.
- **Rate limits:** a rate-limited prefix purge is retried through the queue, not escalated: Purge Everything counts
  against the same limit.
- **Journal:** it lists prefixes as `host/path*`.
- **Code:** `PurgeCollector::prefix()` does the same for your own pages.
- **Off:** `purge.prefixes` set to false purges the categories by their exact URLs again.

The site root is never purged as a prefix (that would be everything): it goes as its exact URL.

### Query string variants

Cloudflare caches `?page=2`, `?sort=price` and any other query string as separate copies (only `utm_*` / `gclid`
bypass the cache). A changed document therefore purges its page, its listings and the site-wide pages by prefix as
well, catching every variant, when Evo's own cache works per query string: **Document caching type** = "based on
Resource ID and $_GET parameters" (`cache_type` 2). With `cache_type` 1 only the exact URLs go. `purge.query_variants`
overrides it (`true` / `false`, default `auto`), and `cloudflare:status` shows which applies.

Cloudflare keys its cache on the query string either way, even with `cache_type` 1: a `[!snippet!]` (pagination,
search) reads `$_GET` on every request, so one cached copy for every query string would serve the wrong page. The
"ignore query string" cache key option is also not available on every plan.

## Files

A file changed from the manager is purged right after the response, on every host of the mapped zones, since one web
root serves them all:

- uploaded, saved, created, renamed, moved, copied, unzipped or deleted in either file manager;
- for a folder, file by file.

Which changes the core reports:

- **Evolution CMS 3.5.x / 3.6.x:** both managers fire the same `OnFileBrowser*` events for upload, rename, move, copy
  and delete.
- **Save, new file and unzip:** these events come with core PR evolution-cms/evolution#2726 (3.6.x).
- **Older cores:** the events come from the media browser only, plus `OnFileManagerUpload` for an upload in the Files
  module. A folder deleted or renamed in the media browser is still purged file by file there: it is listed in the
  before-event.

Each file is purged under its URL as a browser requests it (`logo(1).png`). Where full escaping spells it differently,
that spelling is purged too.

- **New names are purged too:** Cloudflare keeps a 404 for a few minutes.
- **Image variants need no separate purge:** purging the original's URL clears its `/cdn-cgi/image/...` variants.
- **Too many files:** when a change needs more URLs than one purge sends (`purge.batch_size` × `purge.max_batches`,
  counting every host and spelling), the mapped zones are purged whole.
- **Turning it off:** set `purge.files` to `false`.

A plugin that writes files tells aCloudflare with the string event `aCloudflare.FilesChanged`. Paths can be files or
folders, absolute or below the site root:

```php
app('events')->dispatch('aCloudflare.FilesChanged', [['paths' => ['assets/css/site.css', 'assets/images/gallery']]]);
```

A URL with a query string (`site.css?v=3`) is cached separately, and only its exact URL can be purged. Versioned asset
URLs therefore need no purge at all.

A purge does not reach a browser that already cached the file under the static rule's browser TTL (`rules.static`).

Files changed outside the CMS (SFTP, a deploy, an agent on the server) fire no event. Purge them with
`php artisan cloudflare:purge --url=/assets/css/site.css`, or with the event above.

## HTML cache rule

Cloudflare does not cache HTML by default. aCloudflare adds a cache rule (Rulesets API, phase
`http_request_cache_settings`; token permission *Zone -> Cache Rules -> Edit*) that caches anonymous `GET` requests on
the site's own hosts with an edge TTL (`rules.edge_ttl`), overriding the core's `Cache-Control: private`, while browsers
are told not to cache so a purge reaches visitors at once.

The rule matches `GET` and `PURGE`: Cloudflare evaluates cache rules against a purge by URL as a `PURGE` request, and a
rule that matched `GET` only made every URL purge a silent no-op (the API still answers success). Rules applied before
0.1.25 need one Apply.

```sh
php artisan cloudflare:rules              # preview the rule per zone (no API call)
php artisan cloudflare:rules --apply      # create or update it (--queue to run it from the queue)
php artisan cloudflare:rules --refresh    # add exclusions a live rule lacks (runs every hour by itself)
php artisan cloudflare:rules --remove     # delete it
```

A package installed or updated after the last Apply may serve new endpoints that must not be cached. Every hour the CMS
scheduler (`* * * * * php artisan schedule:run`) runs `--refresh`: it adds the missing exclusions to rules that are
already live. It only ever adds exclusions. It never creates a rule, and any other difference (a changed setting or
host, an exclusion that is gone, a rule edited in the dashboard) stays "Differs from the preview" until you apply it.
Turn it off with `rules.auto_refresh`. Firewall rules are not refreshed: apply those yourself.

The same is on the module's Cache rules tab, and available to AI agents as `cloudflare.rules.sync` (eMCP). The rule carries
the ref `acloudflare_html`; only that rule (and the optional static file rule `acloudflare_static`, `rules.static`) is
ever changed. Rules you made in the dashboard are left alone.

Requests are never cached when they hit the manager (its folder is `MGR_DIR`, `/manager` unless renamed) or `/install`
(both under the site's base path), carry a session cookie (`evo_session`, the legacy
session name, `modx_remember_manager`) or `utm_*` / `gclid` (`rules.bypass_marketing`), match an endpoint of an
installed package (sCommerce, aSocial, sMultisite, aMount, sApi, eMCP, aFina, aVoucher), or match the list on the Cache
rules tab. Other packages add their own exclusions by listening to the string event `aCloudflare.CollectBypass`
(`{zone, hosts}`) and returning `{paths: [], cookies: [], query_params: [], source: 'name'}`; a path ending in `*` is a
prefix. An exact path of a package is excluded with and without a trailing slash, since a site may redirect one to the other.

### Documents Evo does not cache

A document with **Cacheable** off (`cacheable = 0`) is not cached at the edge either, without growing the rule: its
page sends `X-Acf-Cache: bypass`, and Apply adds one Cache Response Rule (phase `http_response_cache_settings`, ref
`acloudflare_uncached`, the same *Cache Rules -> Edit* permission) that sets `no-store` for Cloudflare only on such
responses. Visitors get the origin's headers as sent, `Set-Cookie` included. Switching the flag takes effect with the
next request: saving the document purges its cached copy. The tab lists these pages under "Pages Evo does not cache"
and says when the response rule is not on the zone yet; `rules.uncached_header` (default `true`) turns it off.

The flag is read from the database, because Evo reports every page rendered from a view-file template (Blade, Latte)
as not cacheable while it renders it. For such templates Evo's own page cache is never used, so the flag only decides
the edge: switch it on for every page that is the same for every visitor, categories and filter pages included.
Pages a package renders over a document (sCommerce products) get no header. With database templates, Evo's page cache
keys a page on its id and GET parameters only, so a category whose filters live in the path (sCommerce
`/category/color=red/`) needs `cacheable = 0` there, and it is then not edge-cached.

The header does nothing when the response rule is missing or the token lacks the permission, so keep per-visitor pages
(a cart, checkout, an account, the login form) on the list as well.

Documents with a content type other than `text/html` (and documents the template scan flags) are listed on the tab with
a one-click exclusion. When a rule was already live before automatic exclusions were dropped, the documents the old
automatic exclusion listed were copied into the person's list once, so the live rule did not change on its own.

Exclude every page whose content depends on the visitor: a cart, checkout, an account. With the rule's edge TTL
Cloudflare caches the page and strips its `Set-Cookie`, so the copy is the same for every visitor without a session
cookie, and none of them gets a session from it. (The core checks CSRF tokens only for a manager session, and the
manager is always excluded.) `cloudflare:rules` names the suggested pages that are still cached.

The tab shows two lists, **Cached by CF** and **Not cached by CF**. Every part of the rule (a path, a cookie, a query
parameter) has a button: (✕) takes it out of the expression, (+) adds one. Taking out a part another source added
(a package, the core) is remembered as an override in acf_state `rules_overrides` and listed under "Taken out by you",
where (+) restores it. An exact path a person keeps cached is cached even under an excluded prefix. "Check a URL" says
whether a path is cached and which line decides.

The rule takes the shorter of two shapes (`rules.path_mode`, default `auto`):

- `deny` lists what is not cached; every other path on the hosts is cached.
- `allow` lists every published page that is cached (excluded pages left out); anything else, such as package routes
  or addresses that are not pages, is not cached. A page that appears, goes or moves re-syncs a live listing rule
  through the queue; editing a page does not. `auto` never lists pages while a package serves pages that are not
  documents (sCommerce products, or a `CollectBypass` listener answering `pages: true`): those would go uncached.

Exact paths share one `in {...}` set, so each costs its own length plus three characters. Listing pages is considered
only up to `rules.pages_limit` published documents, and not built at all when four characters a page could not beat
the `deny` expression. Cloudflare refuses expressions over 4096 characters (`rules.max_expression`): such a zone is not
sent, the live rule stays as it was, and the tab says so.

With sLang, the list on the Cache rules tab (and listed pages) count under every front-end language: `/cart/` also
excludes `/en/cart/`, following sLang's URL segments and whether the default language has a prefix.
Package endpoints and event answers are not language-routed and stay as given.
