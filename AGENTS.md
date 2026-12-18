# AGENTS.md - aCloudflare

Context file for AI coding agents. Package `elcreator/acloudflare`, namespace `Elcreator\aCloudflare\` -> `src/`,
PHP 8.3+, an **Evolution CMS 3.5.2+** plugin (`evolutioncms-plugin`). It connects a site to Cloudflare on the Free
plan ("APO for Evo": edge-cached HTML purged on content change). `docs/ROADMAP.md` is the maintainer's working
notes, kept outside git; when it is absent, the code, its docblocks and this file are what you have.

## Layout

```
config/aCloudflare.php       merged under cms.settings.aCloudflare (site override: core/custom/config/cms/settings/aCloudflare.php)
database/migrations/         acf_purge_jobs (+zone_id), acf_ip_actions (+zone_id), acf_state, acf_redirects; permissions acloudflare, acloudflare_manage
lang/en/global.php           the only locale; other locales are produced by a translator afterwards
views/                       page.blade.php (module page, plain Blade + inline JS; evo-ui assets only when present), setup-steps.blade.php
                             (how to connect a zone: Overview and every tab without one), denied.blade.php
src/early.php                composer autoload.files: runs before the CMS; nothing from Illuminate or evo() here.
                             Calls Support\EdgeEnvironment::boot() (real visitor IP + scheme)
resources/cloudflare-ips.php bundled Cloudflare ranges (fallback for core/custom/config/aCloudflare/ips.php)
src/aCloudflareServiceProvider   register(): config + task type. boot(): migrations/lang/views, sTask worker, listeners, eMCP, module
src/Http/routes.php          module routes (relative to the module group; `mgr` middleware already applied)
src/Http/Controllers/        Controller (CSRF + JSON envelope), PageController (page), ApiController (JSON endpoints)
src/Manager/                 Actions (every page/agent action behind its permission), Dashboard (page data, no API
                             call), ActionException (refusal + HTTP status), Ui (evo-ui detection, `$evoUi` test seam)
src/Mcp/                     Operations (plain, tested), Registration (soft eMCP registration), ToolProvider,
                             CloudflareTool + Tools/ (StatusTool, PurgeTool, RulesSyncTool, UnderAttackTool): only eMCP ever loads these
src/Queue/                   Dispatcher, Queue, SystemQueue (CMS task queue), STaskQueue (sTask), Job, Jobs
src/Console/JobHandler       the `acloudflare.job` system task handler (file-guarded on the core interface)
src/Workers/JobWorker        sTask worker (file-guarded: only exists when sTask exists)
src/Support/                 Config, Lang, Paths, State (acf_state JSON), TokenStore (the only token reader/writer),
                             EdgeEnvironment (pure apply()), EdgeSettings (realip.php toggle, file IO), EdgeRanges
                             (cache/bundled ranges, refresh from GET /ips), WhatSiteSees (settings-page check)
src/Zones/ZoneMap            host / sMultisite key -> zone id; stored in core/custom/config/aCloudflare/zones.php
src/Zones/ZoneDetector       fills sites without a zone from GET /zones (longest domain suffix; never touches a set id)
src/Api/                     Client (Guzzle), ApiException, Response, FakeCloudflare (handler), TokenCheck, TokenPermissions
                             (the permission rows: page table + create-token links)
src/Purge/                   PurgeCollector (request singleton), Purger (send + journal), PurgeJob (`purge`), UrlBuilder,
                             DocumentTree (site_content parents/children + makeUrl)
src/Listeners/DocumentEvents CMS document/layout events, OnSiteRefresh, CommandFinished(cache:clear-full) -> collector
src/Listeners/FileEvents     OnFileBrowser* / OnFileManagerUpload / aCloudflare.FilesChanged -> file URLs on every mapped host
src/Integrations/            soft adapters (Integration base, available() lazy): SCommerce, SSeo, ADataForSeo, AImage
src/Rules/                   BypassRegistry (exclusions from every source, suggestions, page paths), Overrides (one-click parts), PathPlan (deny/allow shape), Languages (sLang prefixes: page paths under every front language), Adapters (soft package table),
                             CacheRuleBuilder (pure rule/expression builder), RuleSync (preview/apply/remove), RuleSyncJob (`rules_sync`),
                             PhaseRules (own-rules writer for any ruleset phase: cache, WAF custom, rate limiting)
src/Doctor/                  ZoneDoctor (zone settings vs recommendations, one-click fix), TemplateScan (documents not to
                             edge-cache), OriginCheck (local CMS/origin checks + edge fetch through a plain Guzzle client)
src/Console/                 also DoctorCommand (cloudflare:doctor), RulesCommand (cloudflare:rules), PurgeCommand (cloudflare:purge), StatusCommand (cloudflare:status),
                             IpsCommand (cloudflare:ips, scheduled daily 04:17), ExpireCommand (cloudflare:expire, every 5 min:
                             IP rule expiry + panic revert, each in its own try)
src/Analytics/               GraphQl (GraphQL Analytics fetch + acf_state store, edgeStats ranges), PathGroups (pure path ->
                             home|listings|documents|assets|other), Widget (OnManagerWelcomeHome), WebAnalytics (RUM toggle), Format
src/Edge/                    EdgeService (`acloudflare.edge` binding), IpActions (the only place rules are placed/lifted),
                             Policy (never-block guard), IpActionJob (`ip_action`), ThreatListener (aAnalytics events),
                             Suggestions (acf_state `ip_suggestions`), Signals (soft `aanalytics.signals` accessor)
src/Security/                Turnstile (widget + siteverify, plain Guzzle, handler binding `aCloudflare.turnstile.handler`),
                             TurnstilePipe (login pipe), TurnstileHooks (pipe config, login form, sCommerce rule, Blade, Latte),
                             FormListerRule, LatteExtension (file-guarded on Latte\Extension), WafTemplates (manager
                             protection + login rate limit), Panic (Under Attack with automatic revert), Toggles (switches)
src/Support/                 also TurnstileKeys (site key + secret, like the token), SecretFile (shared safe atomic write)
src/Images/                  CfImage (URL/srcset/tag + every template entry point), ImageHooks (Blade, Latte), LatteExtension
                             (file-guarded on Latte\Extension), Quota (images x widths estimate)
src/Redirects/               Sources (package list, sSeo s_redirects, move log, weblinks; validation), RedirectList
                             (acf_redirects + recordMove), RedirectSync (Single Redirects preview/apply/remove, quota),
                             RedirectSyncJob (`redirects_sync`), NotFoundSuggestions (aAnalytics 404 report -> sSeo / list)
src/Console/RedirectsCommand cloudflare:redirects --preview|--apply [--queue]|--remove [--zone=]
src/Origin/                  Snippets (nginx, Apache, firewall + refresh script + timer, AOP: text only), CertificateCheck
src/Console/ServerCommand    cloudflare:server --nginx|--apache|--firewall[=nftables|ufw|iptables]|--aop (prints only)
src/Console/DemoCommand      cloudflare:demo --seed [--force] (throwaway sites only: simulator on, sample data)
tests/                       Pest, borrowed core autoloader, in-memory SQLite built by the real migrations
ci/                          shared Evo plugin pipeline copied from aMount (only plugin.env, smoke-extra.sh and the demo
                             files differ): compose.yaml (test|build|serve, image acloudflare-ci:local, project
                             acloudflare-ci), compose.demo.yaml + demo.sh (project acloudflare-demo, port 8081)
.github/                     workflows ci.yml (unit + install/smoke + eMCP tools) and build.yml (zip, GHCR images)
```

## Facts and traps

- **The site never waits on Cloudflare.** Front-end requests make no API calls. A purge caused by a save runs
  after the response through `evo()->deferAfterResponse()`: the core worker takes one task per minute, too slow for
  "save, then look". The queue is for retries and long jobs only.
- **Queue contract**: `Dispatcher::push(string $job, array $payload, ?string $key, int $userId)`. A job is a class
  implementing `Queue\Job`, registered by name with `Jobs::register('name', Class::class)` (do it in the provider's
  `register()`, since the worker resolves jobs before boot). Only the name and a JSON-safe payload travel, so an unknown
  name fails the task loudly. `$key` deduplicates while a task is still **queued**; a running one does not absorb a new
  push, because it may have read stale state.
- **One system task type `acloudflare.job`**, registered in `register()` (the consumer `system:task-worker` is a CLI
  process with no manager), `concurrent`, permission `acloudflare`, guarded against a double registration and a core
  without `SystemTaskRegistry`.
- **Soft dependencies only**: `require` is `php` + `evolution-cms/evolution`, and a test keeps it that way. sTask,
  sMultisite and eMCP class names are strings (`'Seiger\sTask\...'`) checked with `class_exists` inside try/catch;
  only the file-guarded `Workers\JobWorker` extends a real sTask class.
- **`STaskQueue::ensureRegistered()` touches the DB**, so the provider calls it only in console/manager requests.
- **`registerRoutingModule` refuses outside the backend**, so the routes exist only in the manager. The prefix is a
  hash of the module name: nothing may hardcode a module path.
- **Config merge replaces top-level keys**: a site override of `limits` loses the other `limits` defaults.
  `Support\Config` accessors carry their own defaults; read settings through them.
- **`acf_purge_jobs.everything`** marks Purge Everything (then `urls` is null); not named `all`, a reserved word in
  MySQL/PostgreSQL that also clashes with `Model::all()`.
- **The API token never lives in the database** (not in system settings, not in `site_plugins.properties`): only
  `core/custom/.env` (`CLOUDFLARE_API_TOKEN`) or a file outside the web root. `acf_state` holds internal state only.
- **Translations outside a request**: use `Support\Lang::get($key, $replace)`. It falls back to the English file when
  the translator is missing or echoes the key. Plain `__()` in a worker or a unit test breaks. Never translate in a
  provider's `register()`: the translator would cache the group before `boot()` adds the `aCloudflare` namespace.
- **Never call `response()` in a controller**: the CMS helper needs a booted container. Use `new JsonResponse(...)`.
- **Backslashes**: never write a class name containing `\a` through a double-quoted shell/Python string (it becomes a
  BEL character). Use the editor tools.
- **No real Cloudflare API calls in tests**: Guzzle `MockHandler`. Never use API keys found in projects.
- **Token sources** (`Support\TokenStore`, first wins): process env `CLOUDFLARE_API_TOKEN`, the same line parsed from
  core/custom/.env (the CMS caches its env), then `token.file` from config (empty =
  `core/custom/acloudflare/.token`, see `Config::tokenFile()`). Saving from the manager writes only
  `token.file` (atomic, mode 600) and refuses an unset or relative path, `..`, or one under the web root other than
  `core/custom/` (the nearest existing ancestor is canonicalised, so a first save into a new dir is checked too). A .env token
  shadows the file: show `source()`. Logged/thrown API messages replace the token with `[token]`; the token check cache
  stores only a 12-char salted hash fingerprint (never the masked form, its ends are real characters). A test scans
  every table, the event log and zones.php for the token.
- **Guzzle comes from the core**, not `require` (a test pins `require` to php + CMS).
- **API transport** (`Api\Client::handler()`): `api.fake_api` -> `FakeCloudflare` (a Guzzle handler, so the demo runs
  the real Client code); else a handler bound as `aCloudflare.http.handler`; else the network. `http_errors` is off and
  every non-success envelope becomes `ApiException` (`getCode()` = first `errors[].code`, `httpStatus`, `retryAfter`,
  `limit()` parsed from the message: limits are never hardcoded). Errors are logged via `evo()->logEvent` (source
  `aCloudflare`, type 2 transient / 3 otherwise) unless the call passes `$log = false`.
- **TokenCheck** classifies a probe: auth refusal (401/403, `ApiException::AUTH_CODES`) = missing; success or the
  refusal the probe expects (400 for the purge probe, 404 for ruleset entrypoints; never 7000/7003) = granted;
  anything else (wrong zone id, 5xx, 429) = unknown (null). Inconclusive results are not cached. The purge probe is
  `POST purge_cache {"files": []}`, rejected as invalid, never a real purge. Analytics counts only when GraphQL
  returns the zone. GraphQL (`Client::graphql`) has
  its own envelope: HTTP 200 with `errors[].extensions.code = authz`.
- **Token permissions shown to a person** come only from `TokenPermissions::ROWS` (sets minimal / full / extra, nothing
  mandatory); docs/configuration.md repeats the table. The create-token link uses Cloudflare's template URL: user tokens
  take short keys only and unknown keys are dropped silently. Documented keys have `sure`; `cache_settings` and
  `zone_waf` are UNVERIFIED, `single_redirect` / `bot_management` are guesses after the group names (all marked `*`
  on the page). Probes are
  GETs: "available" may mean Read only. `bot_management` needs Bot Management Edit, not Zone Settings; not probed,
  because an unknown answer would keep the whole check from being cached.
- **Missing permission -> Cloudflare link**: `Client` records the paths Cloudflare refused for a permission (not
  GraphQL, which refuses plan datasets alike; not a bad token: 401, 1000, 6003, 6111) until `Client::refusals()`. `Controller::respond($action, $row)`: every route that
  calls Cloudflare names its `TokenPermissions::ROWS` key; a refusal (row from `TokenPermissions::forPath()`, else the
  route's) or an outcome `status` read_only|denied adds `permission {key, label, edit, create, message}` to the answer
  (ok or not). `token/check` passes none (the table shows it). `edit` = the token list: Cloudflare documents no edit
  URL and no edit prefill; editing keeps the token value (UNVERIFIED: not stated in the docs). The page shows it (flash stored as JSON), renders the same
  link for false table rows and stored read-only states (`views/permission-fix.blade.php`), and after a
  `data-acf-cloudflare` click re-runs `token/check` when the tab is shown again (managers only, sessionStorage flag).
  `api.fake_permissions` limits the simulator for the demo.
- **ZoneDetector** runs on POST `/zones/detect` and before every `/token/check` (the token form chains into it), never
  on render. Answers `detect {found, message}`; the explicit button gets 422 when nothing was found. Sites without an
  id of their own are open; one inheriting the default keeps it unless the token sees the default zone and it serves
  another domain (multisite: each domain its own zone). `setup.unzoned` lists sites without any zone for the Overview.
- **ZoneMap** reads zones.php with `require` (not `config()`, which is compiled into a cache) and calls
  `opcache_invalidate` after writing. Sites: sMultisite (`class_exists` + `check_sMultisite` + `s_multisites`, active
  rows, key + domain; a local/empty `default` domain falls back to `EVO_SITE_HOSTNAMES` / `purge.site_url` /
  `site_url`), else `EVO_SITE_HOSTNAMES` (comma list), else the site URL host. `www.` is matched both ways.
- **sMultisite document URLs**: never `makeUrl(..., 'full')`: sMultisite's `OnMakeDocUrl` (backend, also console)
  prefixes its domain to what makeUrl built, so 'full' doubles the origin. `UrlBuilder::forDocument()` takes
  `makeUrl($id)`: absolute (the listener) as is, a path onto `siteHost($id)` (top ancestor = `s_multisites.resource`,
  top-level pages = resource 0 = default site; `ZoneMap::multisiteRoots()`), else the site URL.

- **Purge flow**: `PurgeCollector::instance()->add(urls, reason, host?, documentId?)` / `all(reason, host?)` only
  collect; one `evo()->deferAfterResponse()` flush per request (console: held until `OnCacheCleared`, any
  `CommandFinished` or shutdown via `release()`, so the CMS page cache is gone first; reason `manual` goes at once). `Purger::purge()` dispatches
  `aCloudflare.CollectPurgeUrls` per (reason, document, host) group (payload wrapped as `[$payload]`: an associative
  array would be spread into arguments), makes URLs absolute (`UrlBuilder`), drops localhost/unmapped hosts with a
  log line, groups by zone (one `acf_purge_jobs` row per zone, `zone_id` column) and sends.
- **Merge window** (`purge.window` s, 0 = off): a zone purged less than that ago is not called; its rows stay
  `queued` and go with the next purge of that zone after the window or the queued `purge` job (key
  `acloudflare:purge`), which drains every queued row. Nothing sleeps in the after-response callback.
  `cloudflare:purge` passes `$now = true`.
- **Batches/escalation**: batch size = learned `acf_state.purge_files_limit` (from `ApiException::limit()`), else
  `purge.batch_size`. Rate-limited or > `purge.max_batches` batches: Purge Everything, a log line, `everything = 1`
  and `cf_error` = the escalation note on a *done* row (urls kept). Transient: row back to `queued`, `attempts`++,
  job pushed; gives up at `purge.max_attempts`. Auth/other refusals: `failed`. The worker does not check task
  permissions, so creator-less (`created_by` null) retry tasks run.
- **URL base**: `purge.site_url`, else `EVO_SITE_URL`, else `site_url`; a loopback candidate loses to a real one.
  Under CLI the core sets `EVO_SITE_URL` from no request (`define.inc.php`): localhost or the first
  `EVO_SITE_HOSTNAMES` host, always http. The console flush and `sendZone()` catch every throwable (log / requeue).
- **Document triggers** (`Listeners\DocumentEvents`, registered in `boot()` on every request: the scheduled
  publish sync fires `OnDocPublished` on the front end). Handlers return nothing and catch everything:
  `invokeEvent()` collects answers and `onBeforeMoveDocument` takes a non-null answer as the new parent.
  Old URLs are read in the *before* events (alias listing still old); parents/children come from `site_content`,
  never the listing, which the core refreshes only after `OnDocFormSave`. A URL change is detected from the row
  (alias, parent) as well as `makeUrl()`. `onAfterMoveDocument` ignores `old_parent` (core bug) and reads the parent
  from the table. DocumentEdit sends `{user}` = the id to `OnBeforeDocFormSave`. More descendants than
  `batch_size * max_batches`: Purge Everything. `OnCacheUpdate` / `OnEmptyTrash` are deliberately not listened to.
  Layout saves follow `purge.layout_change` (purge | ask -> acf_state `layout_change_pending` | off). A site with no
  zone mapped collects nothing (checked once, lazily).
- **Real visitor IP** (`Support\EdgeEnvironment`): runs from `autoload.files`, i.e. before `define.inc.php` fixes
  the scheme / `EVO_SITE_URL` and before the session; `EVO_CORE_PATH` is not defined yet, so `EdgeSettings` finds
  core/ from Composer's registered vendor dir. Skips CLI/phpdbg, and does nothing unless
  `core/custom/config/aCloudflare/realip.php` returns `['enabled' => true]` (missing = off; the doctor/settings
  page will write it via `EdgeSettings::setEnabled()`). Only a peer inside the ranges is believed: then
  `REMOTE_ADDR` = valid `CF-Connecting-IP`, original in `CF_PEER_ADDR` (its presence = already applied, so a second
  pass is a no-op), `HTTP_X_FORWARDED_FOR` = visitor (removed without a visitor), `HTTP_CLIENT_IP` removed, and
  `CF-Visitor` https -> `HTTPS=on`, `SERVER_PORT=443`, `REQUEST_SCHEME=https`. A non-Cloudflare peer (incl. nginx
  `real_ip` already applied) leaves `$server` identical. Any throwable is swallowed.
- **FrankenPHP worker mode**: `autoload.files` runs once per worker; call `EdgeEnvironment::boot()` at the start of
  each request (idempotent). `workerMode()` checks `FRANKENPHP_WORKER` (unverified).
- **Ranges**: `EdgeRanges::load()` = ips.php cache when valid, else the bundled file. `refresh()` sends no
  Authorization header (`Client` omits it for an empty token), refuses empty families, bad entries, swapped
  families and prefixes wider than /8 (v4) or /16 (v6), and keeps the old file. Files are written atomically with
  `opcache_invalidate` (`EdgeSettings::write`).
- **Request trust**: with the toggle on, `register()` merges the ranges into `Request::setTrustedProxies()` with
  only X-Forwarded-For|Proto (ORed with an existing header set). Tests restore the static state.
- **Integrations** take the detected class name in the constructor (tests pass a stand-in class); `available()` =
  `class_exists` + `Schema::hasTable`, asked on the first event. sSeo/aDataForSeo/aIMage event names are proposals,
  not confirmed upstream hooks; sCommerce payload shapes are read defensively and unverified.
- **`aCloudflare.Purged`** payload: `{host, urls: list, all: bool, reason (comma-joined), at: ATOM}`, one per host.
- **Manager page / HTTP contract** (routes relative to the module group): `GET /` page, `GET /status`,
  POST `/purge` (`urls` text|list + `host`, or `document`), `/purge-everything` (`confirm`=1, also clears
  `layout_change_pending`), `/layout/dismiss`, `/token` (`token`), `/token/check` (calls Cloudflare), `/zones/detect`, `/zones`
  (`zones[siteKey]` + `default`; missing `default` keeps the current one; '' = inherit the default; stored keys that
  are not discovered sites survive; the form shows `ZoneMap::stored()` ids, never the inherited default as a value), `/realip` (`enabled`). Answers
  `{ok:true,...}` or `{ok:false,error,message[,errors]}` with 403 forbidden / 419 csrf / 422 invalid|nothing / 500 store.
  `acloudflare` = look, `acloudflare_manage` = every POST. The controllers check the CSRF token themselves
  (`X-CSRF-TOKEN` or `_token` vs `$_SESSION['_token']`, fail closed): core `VerifyCsrfToken` fails closed only from 3.5.8.
  Manual purges go through `Purger::purge($requests, true)`; an empty outcome list is 422 `nothing`, a refused
  purge is `ok:true` with `failed > 0`. The page is server-rendered; JS posts and reloads (flash in sessionStorage).
  Base URL = path only (`getBaseUrl() . getPathInfo()`): behind Flexible SSL the origin sees http. Views translate through `$t('key')` (= `Lang::get`), which SupportTest scans.
- **Page colours**: only through the `--acf-*` variables of `page.blade.php` (light values, dark ones under
  `body.acf[data-theme-mode="dark"]`), and a rule that sets a background also sets the text colour. evo-ui's
  `.evo-ui-page body` (text, background) and `color-scheme: dark` (inputs, buttons) apply to this page too, also on 3.5.x.
  `Ui::theme()`: evo-ui's theme, else dark only for the core's `darkness`.
- **eMCP** (`Mcp\Registration::register()` from `boot()`, not gated on the backend): needs `mcp.enabled`, the
  contract interface and the registry class (names as strings). `cloudflare.status` (read-only, cached check only,
  no paths/token), `cloudflare.purge` (`WritesSite`; `urls` + `host` or `document`; no Purge Everything) and `cloudflare.rules.sync` (`WritesSite`; preview unless `apply: true`, which needs `acloudflare_manage`). Rights
  come from `evo()->hasPermission()` under eMCP's runAs session. Tests must never define the real eMCP names
  (ProviderTest asserts they are absent): the fake registry uses test-only names through the seams.
- **Edge contract** (`acloudflare.edge`, version 1, bound in `register()` only when enabled; no IO in the
  constructor, no method throws). `isProxiedRequest` = `CF_PEER_ADDR` set or `REMOTE_ADDR` in the ranges (never a
  header alone); `visitorCountry` only when proxied, `XX` -> null; `htmlEdgeCached` reads acf_state
  `html_cache_rule` `{zones: {<zone id>: {active: bool}}}` (C08 must write it); `canBlock` uses
  `TokenCheck::cached()` only; `edgeStats` via `Analytics\GraphQl::range()` (see Analytics). `html_cache_rule` is written by `Rules\RuleSync`. Binding callers are automatic: `blockIp` obeys
  `security.auto_respond` (off -> stored as a suggestion, returns false; challenge -> block downgraded).
- **IP actions** (`Edge\IpActions`): single addresses only (no CIDR), one `acf_ip_actions` row per zone
  (`zone_id`, migration 000004), row inserted before the POST and deleted if Cloudflare refuses (a duplicate rule is
  never adopted). Repeat = PATCH of our rule; an automatic source (`aAnalytics`, `contract`) never touches a
  `manager` rule. Automatic TTL: default when null, capped at `max_ttl`; a person may place a permanent one.
  Contract `challenge` = Cloudflare `managed_challenge`. Notes prefixed `[aCloudflare] `. Lift/expire: a 404 on
  DELETE counts as lifted, other failures stay for the next run. `aCloudflare.IpActioned` after place/lift
  (`mode: unblock` for lifts, source `expire` from the command).
- **Policy guard** (`Edge\Policy::refusal`, also run inside the job): invalid, `no_ranges` (fail closed),
  `cloudflare`, `private` (priv/reserved; documentation ranges pass, tests use them), `server` (SERVER_ADDR,
  LOCAL_ADDR, host name addresses, `security.server_ips`), `allowlist`, `good_bot` (signals verified bot: aAnalytics v1 `actorScore()['verified_bot']` is the crawler's name or '', or
  forward-confirmed rDNS under `BOT_SUFFIXES` when `verify_bots`; no DNS on the listener path).
- **Threat listeners** never call Cloudflare: `ThreatDetected` (observe ignored) -> suggestion, or a queued
  `ip_action` place (key `acloudflare:ip:place:<ip>`); `ThreatCleared` -> forget the suggestion, queue a lift
  (key `...:lift:<ip>`) only when an active `aAnalytics` row exists. Payloads accepted wrapped or spread.
  A cleared IP is marked in acf_state `ip_cleared`; a queued place carries `at` and is dropped when cleared since.
  The job throws when Cloudflare refuses (`reason: api`), so the task shows as failed.
- **Cache rules** (`Rules\RuleSync`): `preview()` builds rules locally (no API call) and `apply()` sends exactly those
  (test compares MockHandler bodies with the preview). Own rules are recognised by `ref` only (`acloudflare_html`,
  `acloudflare_static`). Entrypoint 404 (quiet, not logged) -> one PUT of the entrypoint with our rules; otherwise only
  per-rule POST (`position.before = ""`: first, so a person's later rules win) / PATCH / DELETE, never a PUT that would
  carry foreign rules. Equality via `CacheRuleBuilder::comparable()` (ref, description, expression, action,
  action_parameters, enabled). One rule per zone, scoped with `http.host in {...}` to the zone's hosts (both www forms,
  plus hand-written host keys of zones.php). State `html_cache_rule.zones[<id>]` = `{active, rule_id, ruleset_id, hash,
  static, applied_at}`; a failed zone keeps its previous state. `hash` vs the preview = "out of date" on the page.
- **Bypass registry**: kinds `paths` (exact, or prefix with trailing `*` -> `starts_with`), `cookies`
  (`http.cookie contains`), `query_params` (name -> `query contains "name="`, `prefix*` -> `contains "prefix"`).
  `BypassRegistry::normalize()` rejects quotes, backslashes, whitespace/control chars and inner `*`, so listener
  answers cannot break out of the expression. Event `aCloudflare.CollectBypass` payload `{zone, hosts}` (wrapped),
  answer `{paths, cookies, query_params, source?}`; sources are named `event:<source|index>`. Legacy session cookie =
  `SESSION_COOKIE_NAME` / `genEvoSessionName()` from the core. Evo's `cacheable` is not a path source: `cacheable = 0`
  pages send `X-Acf-Cache: bypass` (`Edge\UncachedHeader` on `OnWebPagePrerender`, flag read from the DB because view
  templates force `documentObject['cacheable']` to 0; `type != document` such as sCommerce products is skipped) and
  `RuleSync` keeps one rule in phase `http_response_cache_settings` (`CacheRuleBuilder::uncached()`, ref
  `acloudflare_uncached`, `no-store` cloudflare_only; verified live: matches, keeps `Set-Cookie`, same token
  permission). That phase is read only when a rule is wanted or state `uncached` says one was sent. `uncachedPages()`
  lists them; `suggestions()` drops them while `rules.uncached_header` is on. Documents with
  `contentType != text/html` (published, not deleted, no weblinks, up to `rules.documents_limit`) are
  only `BypassRegistry::suggestions()`; `migrateDocuments()` copies them into the user list once (flag
  `rules_documents_migrated`) when a rule is live. Overrides (`Rules\Overrides`, acf_state `rules_overrides`
  `{cache: paths, cookies, query_params}`) are applied in `collect()` (`removed`, `keep` in its answer). Shape:
  `Rules\PathPlan::choose()` - `deny` (not (...)) or `allow` (`path in {pages}`, pages from `pagePaths()` minus excluded
  plus kept), `auto` = shorter; `status()` answers "cached?" for a path. Preview fields `mode`, `allow`, `alternative`,
  `bypass`, `removed`, `keep`, `max_length`, `too_long`; apply refuses a zone over `rules.max_expression` (4096) without
  an API call. State also records `mode`; `RuleSync::queueForPages()` (DocumentEvents on publish/delete/move/new page)
  re-syncs only a live `allow` rule. User list in acf_state `rules_bypass_user` (max 1000 per kind); saving it or a
  one-click part queues `rules_sync` (key `acloudflare:rules`) when a rule is live. Manager routes: POST `/rules/apply`
  (`zone?`), `/rules/remove` (`confirm`=1), `/rules/bypass` (`paths`, `cookies`, `query_params` text), `/rules/part`
  (`op` cache|exclude, `kind`, `value`), `/rules/check` (`path`). Only Free-plan operators (no regex `matches`).
- **Settings doctor** (`Doctor\ZoneDoctor`): `run()` sends GETs only (`zones/<id>/settings` + Smart Tiered Cache at
  `cache/tiered_cache_smart_topology_enable`, which is not under `settings/`) and stores acf_state `settings_doctor`
  `{zones: {<id>: {checked_at, error, can_edit, items: {key: {value, editable, status ok|warn|bad|unavailable, fix}}}}}`.
  `fix($zone, $key, $value = null)`: without a value the recommendation (SSL steps Flexible/off -> Full ->
  Strict, never straight to Strict); a posted value must be one of `ZoneDoctor::OPTIONS[$key]` (else 422 `value`, no
  request), so a setting can be changed back or to another value (page: a select on every editable row, also OK ones;
  CLI `--value=`). The zone must be mapped and checked; the cached item is updated from the PATCH
  answer (no re-read). Edit right cannot be probed (the token check GET proves Read only): an auth refusal of a PATCH
  sets `can_edit = false` (read-only report, no buttons, later fixes send nothing) until the next `run()`. Absent or
  `editable: false` settings are `unavailable`, never a failure. Nothing is ever changed without a click /
  `cloudflare:doctor --fix=<key> --zone=<id> [--value=]`. Setting ids/values and the option lists are UNVERIFIED against a live zone.
- **Template scan** (`Doctor\TemplateScan`): `[!x!]`, `csrf_token()`/`@csrf`/`csrf_field()`, calls of snippets with
  `sendRedirect(` in DB templates, their Blade view (`tpl-<id>` / alias via the view factory, seam), chunks (fixed
  point over chunk-in-chunk) and document content; only published, cacheable, text/html documents; per template a
  count + sample. Document content is read in batches (`chunkById`) and grouped per snippet (`documents` = list of
  `{reasons, documents, sample}`): 10k pages stay a few rows. `TemplateScan::groups()` folds reasons per snippet from
  `via` (stored scans too) into the page's Snippet / Why / Found in columns; ids link to the editors (a=16, a=27). Result stored by the page in acf_state `doctor_templates` (`Dashboard::TEMPLATE_SCAN`).
- **Origin check** (`Doctor\OriginCheck`): `local()` = CLI site URL (`purge.site_url`, else acf_state `cli_site_url`
  recorded by `cloudflare:doctor` in console), worker mode, real IP on/visible, `EnsureNotThrottled` in
  `cms.auth.pipeline` (reported only when it is on and shared Cloudflare addresses break it; never suggested or
  written: whether to throttle is the site's choice). Items are actions for the site's
  admin: no notes about core versions or package history. `network()` uses a plain Guzzle
  client (handler binding `aCloudflare.origin.handler`), never `Api\Client` (the token must not reach the site); DNS
  through a `$resolves` seam; stored in acf_state `network_check`. A home fetch without `cf-ray` (or failed) gets
  `route()`: the address it connected to (`primary_ip`, else this server's lookup incl. hosts file; seam `$addresses`
  `fn(host): {local, dns}`) vs DNS. DNS on Cloudflare = a deliberate local name for the origin (e.g. the name nginx
  listens on): info, and every later fetch is pinned to the Cloudflare address via `CURLOPT_RESOLVE`; DNS not on
  Cloudflare = unproxied record (bad); a cURL 60 then reads as an Origin CA certificate, not a raw failure. The page data (`Dashboard::doctor`) makes no API
  or network call; POST `/doctor/run` (`zone?`), `/doctor/fix` (`zone`, `key`), `/doctor/origin`, `/doctor/scan`.
- **Analytics** (`Analytics\GraphQl`): one totals query per zone (`httpRequests1hGroups` for 24h + `httpRequests1dGroups`
  for 30 days; 7d/30d summed locally) and one path query (`httpRequestsAdaptiveGroups`, 24h, top `analytics.path_rows`
  path/cacheStatus pairs). Stored in acf_state `analytics` `{zones: {<id>: {fetched_at, error, denied, periods{24h,7d,30d},
  hourly, daily, groups{error, rows, items}}}, refreshing_at}`; fresh for `analytics.cache_ttl`, a failure for a fifth
  of it. Only the totals query sets `denied`: an auth refusal confirmed by TokenCheck's probe query (zone not
  readable); a dataset refusal with a readable zone is an error. A path query refusal only empties the groups. A failed
  fetch keeps the previous figures (only `fetched_at`/`error`/`denied` change). The manager
  home and the module page read the store only; `refreshLater()` defers a refresh after the response (lock
  `REFRESH_LOCK` s, needs a token). Cached = cacheStatus hit|stale|revalidated|updating. Dataset/field names UNVERIFIED.
- **Dashboard widget** (`Analytics\Widget`, listener `evolution.OnManagerWelcomeHome`, registered in `registerListeners()`):
  returns `serialize($p['widgets'] + $ours)` or null when hidden (never false: it stops the dispatch). Hidden without
  `acloudflare`, without zones, when `analytics.widget` is off, when the cached token check says Analytics is false or the
  last totals query was refused. Every value through `Widget::esc()` (= `escape_html_and_tags()`, core 3.5.8+, else
  the same escaping); markup carries no brackets/braces/style/script (re-parsed by the manager).
- **edgeStats**: `$host` -> its zone (unknown hosts get the default zone), null sums every mapped zone; <= 72 h hourly rows
  (hours rounded out), else daily rows (UTC days); `$to` is exclusive in both (daily `dateTo` = the day before a
  midnight `$to`). Answers cached in acf_state `analytics_ranges` (30 kept); on a miss
  Cloudflare is asked only in console/manager (`IN_MANAGER_MODE`, `runningInConsole`) - else null. Shape: see docblock;
  `page_views` (not `requests`) compares with human pageviews.
- **Analytics tab** (`Dashboard::analytics`, no API call): totals, cache ratio by path group, daily bars with purge
  annotations from `acf_purge_jobs` (done rows), human pageviews vs edge page views only when `aanalytics.signals` is
  bound (`Signals::humanPageviews` over `today - (N-1) days .. now`: aAnalytics counts every local day the range
  touches, both ends included), RUM per zone. POST `/analytics/refresh` (`zone?`), `/analytics/rum` (`zone`,
  `enabled` 1/0). RUM (`Analytics\WebAnalytics`) is account-level (`accounts/<id>/rum/site_info`, account from
  `GET zones/<id>`), not probed; an auth refusal is stored as `read_only` in acf_state `web_analytics`. "Keep one beacon"
  shows when `Signals::vitalsSummary()` returns an array. Endpoints UNVERIFIED.
- **Turnstile**: keys (`Support\TurnstileKeys`, first complete pair): `turnstile.test_keys` (Cloudflare dummy keys),
  env/.env `CLOUDFLARE_TURNSTILE_SITE_KEY` + `CLOUDFLARE_TURNSTILE_SECRET_KEY`, then JSON `turnstile.keys_file`
  (empty = `core/custom/acloudflare/.turnstile.json`; mode 600,
  same path rules as the token via `SecretFile`). A half pair = off. Off (no keys, `turnstile.enabled` false, package off)
  = every check passes, every widget is ''. `register()` appends `Security\TurnstilePipe` to `cms.auth.pipeline.login`
  once; a flat pipeline list is moved under `*` first (a `login` key in a list makes the core drop the list). The pipe
  vetoes with `ServiceActionException` for every manager login (`Turnstile::managerRequest()`, seam
  `$managerRequest`; checked first: LogInOut passes raw `$_POST`, so a posted `social` must not skip it) and, with
  `turnstile.forms.asocial`, aSocial's form (`social === false`); every other `UserManager::login` caller passes. Token from the attempt data, else `$_POST`. Never log the attempt.
  siteverify answers are memoised per secret+token for the request (tokens are single-use); 5xx/transport errors
  follow `turnstile.fail_open` (logged), `success:false` always refuses. `api.fake_api` answers siteverify locally.
  The manager login form gets the widget plus a wrap of `XMLHttpRequest#send` adding the field to the hand-built
  `ajax=1&username=` body (both login.tpl), and `turnstile.reset()` after a non-redirect answer. sCommerce: listener
  writes into the by-reference `rules` of `sCommerce.CheckoutValidationRules` (opt-in `forms.scommerce`). Snippet
  `cfTurnstile` = string callable `Turnstile::snippet` (evalSnippet calls strings without `;`). Doctor item `turnstile`
  (OriginCheck::local) warns while `use_captcha` = 1. POST `/turnstile/keys` (`site_key`, `secret_key`).
- **Ruleset writes** (`Rules\PhaseRules::sync($zone, $phase, $desired, $refs)`): own rules by `ref` only; entrypoint 404
  (quiet) -> one PUT; else per-rule DELETE / PATCH (compare `PhaseRules::comparable`, which includes `ratelimit`) / POST.
  A new rule goes `after` the nearest earlier desired rule that exists, else `before: ""`, so the desired order holds
  (FakeCloudflare honours both). Existing out-of-order own rules are not moved. Used by RuleSync and WafTemplates.
- **WAF templates** (`Security\WafTemplates`): settings in acf_state `waf_settings` (`allowlist{enabled, ips, countries}`,
  `probes`, `login_rate`; all off by default), validated by `validate()` (IP/CIDR via `EdgeEnvironment::parseCidr`,
  ISO-2 countries; the only barrier, since IP sets are unquoted). `preview()` is local; `apply()`/`remove()` per zone
  over phases `http_request_firewall_custom` (refs `acloudflare_skip`, `acloudflare_manager_allow`, `acloudflare_probes`)
  and `http_ratelimit` (`acloudflare_login_rate`). The skip rule always goes first when third-party paths exist (also
  with no template: it exempts them from "I'm Under Attack") and takes **paths only** from bypass sources other than
  core/marketing/documents/user (never one inside or covering `/manager/`, never cookies or query strings). The
  manager is matched as `path eq "/manager" or starts_with(path, "/manager/")` (a bare prefix would hit /management);
  the folder is `MGR_DIR` under the base URL (`Support\Paths::managerUri()`), never a literal `/manager`.
  Hosts from `RuleSync::zoneHosts()`; the rate-limit rule is zone-wide, `POST` + path `eq "/manager/"` (login.tpl posts
  `?a=0`; other manager forms post to index.php). State
  `waf_templates.zones[<id>]` = `{hash (null after a failed phase), refs, foreign_ratelimit, error, applied_at}`.
  Saving an allowlist that does not cover the visitor (`REMOTE_ADDR`, or `CF-Connecting-IP` when the peer is inside the
  Cloudflare ranges and the override did not run; `CF-IPCountry` for countries) is refused with error key
  `confirm_lockout`; the page asks and resends with `confirm_lockout=1`.
  Phase names, skip parameters, `ip.src.country` and Free rate-limit fields are UNVERIFIED (constants).
- **Panic** (`Security\Panic`): `engage(level under_attack|high, hours)` GETs `settings/security_level`, PATCHes, stores
  acf_state `panic.zones[<id>]` `{previous, level, until, since, by, error}`; a second press keeps `previous` and moves
  `until`. `revertDue()` (from `cloudflare:expire`) reverts at `until` (not before): GET, PATCH `previous` only when the
  level is still ours (else the person's level is kept), drop the entry; a failed revert stays. `$now` closure seam.
  Event `aCloudflare.UnderAttack` `{zone, on, level, until, by}`. Hours: `security.panic_hours` / `panic_max_hours`.
- **Toggles** (`Security\Toggles`): Bot Fight Mode / AI bots on `zones/<id>/bot_management` (PUT carrying every Free
  field read before), Hotlink / Email obfuscation as zone settings (PATCH). `read()` GETs only (also the security level)
  into acf_state `security_toggles`; a permission refusal (`ApiException::isPermissionRefusal()`: auth, not a bad
  token) of a read or a set = item `read_only` with the permission link, never the zone's error text; `report()` reads
  an older snapshot whose error names only such codes the same way. Endpoints/fields UNVERIFIED.
- **Security tab** (`Dashboard::security`, no API call): suggestions (`Suggestions::list`), active `acf_ip_actions`
  grouped by IP, WAF preview + state, panic, switch snapshot. Routes: POST `/security/waf` (settings),
  `/security/waf/apply` (`zone?`), `/security/waf/remove` (`confirm`), `/security/panic` (`level`, `hours`, `zone?`),
  `/security/calm`, `/security/toggles/read`, `/security/toggle` (`zone`, `key`, `enabled`), `/security/ip/place`
  (`ip`, `mode`, `ttl?`, `note?`; source `manager`), `/security/ip/lift` (`ip`, every source; 502 `api` when a delete failed),
  `/security/suggestion/accept` (suggestion's TTL, else `default_ttl`), `/security/suggestion/dismiss`. Buttons with
  `data-acf-confirm` ask first.
- **eMCP `cloudflare.under_attack`**: `DestructiveSite` (eMCP's destructive gate on top of the write gate); listed by
  `ToolProvider` only when `interface_exists('EvolutionCMS\eMCP\Contracts\DestructiveSite')`. `enabled: false` = end
  now; an unparseable `enabled` is refused. `cloudflare.status` carries `under_attack`.
- **cfImage** (`Images\CfImage`): every entry point calls `render()` (never throws). Rendering makes no API call
  and no DB write; the decision is memoised per request (`CfImage::make()` shares one instance; `reset()` for workers
  and tests). `images.transformations` on/off, or `auto` = the zone of the request host (`ZoneMap::make()`) has
  `image_resizing` on/open in the stored `settings_doctor` report (`ZoneDoctor` records it from the settings list it
  already reads; setting id UNVERIFIED). Unknown/local host = fallback: the source unchanged, or (`images.fallback =
  webp`) `app('HelperProcessor')->phpThumb($path, 'f=webp,...', false)` (no Accept-dependent variant: HTML is
  edge-cached). Only local jpg/jpeg/png/webp/avif without query are transformed; SVG/GIF/data:/foreign hosts/`..`
  pass through. No upscaling: width/height = min(requested, intrinsic); srcset widths <= intrinsic and <= 2x the
  requested width. Intrinsic sizes: cache store keyed by path+mtime+size, plus a static memo. Snippet `cfImage`,
  `@cfImage(src, opts)`, Latte tag `{cfImage ...}` (UNVERIFIED without aLatteX), `CfImage::prepare` for DocLister,
  `CfImage::gallery` for sGallery. Registered whenever the package is on (not tied to Turnstile).
- **Origin kit**: `Origin\Snippets` is pure text from `EdgeRanges::data()`; nothing is written or applied. The refresh
  script (root) downloads `www.cloudflare.com/ips-v4|v6` itself, validates each line, refuses short lists before
  touching rules, and only handles 80/443. Doctor items may carry `snippet` (nginx | apache | firewall | aop);
  `Dashboard::doctor()['snippets']` renders those for the page (`<details>`), the CLI prints the command.
  `Origin\CertificateCheck` runs inside `network()` (a click), never `local()`: source seam
  `aCloudflare.origin.certificate` (`fn(host): PEM|parsed array|null`; tests/acf-helpers.php binds a null source), default
  `origin.certificate_file` or a TLS handshake to `origin.tls_address` with SNI. SSL mode from the stored doctor report.
  `network()` also adds `OriginCheck::images()` (keys `images:<zone>`, `images_quota`; folder scan, so never on render).
- **Redirects at the edge** (`Redirects\RedirectSync`, phase `http_request_dynamic_redirect`, one rule per redirect,
  ref `acloudflare_redirect_` + sha1(hosts|path) so a new target is a PATCH). `PhaseRules::sync()` accepts a ref
  **prefix** for ownership; foreign rules are never sent, stale own rules are deleted. Sources in priority order (first
  wins per zone+hosts+path): package list (manual, suggestion), sSeo (`class_exists` + `s_redirects`; columns
  `old_url/new_url/type/site_key` UNVERIFIED; site_key = a ZoneMap entry key -> that site's hosts, else the old URL's
  host, else every zone), `move` rows, published weblinks (`type = reference`, content id / `[~id~]` anywhere / URL;
  status `redirects.weblink_status` 302 like the core; host = `UrlBuilder::siteHost()` under sMultisite, else
  host-less; sMultisite root weblinks are skipped). An item whose `site_key` is a known site without a zone is
  skipped as `no_zone` (never every zone). Old addresses: path only
  (query/fragment/`*`/quotes/backslash/space skipped with a reason, shown on the tab); targets live in
  `action_parameters` only. **Targets stay site paths** (`Sources::resolveTarget`: `[~id~]` -> document path, a URL on a
  local host -> its path) and get `https://<rule host>` in `RedirectSync::targetOn()` (the item's host, else the first
  non-www host of the scope): the console/worker builds CMS URLs on `http://localhost/`, and a test proves the console
  build has the same hash as the manager's. Quota: never hardcoded; a refusal
  whose message names a number (`ApiException::limit()`, "N out of M", "quota|limit|maximum ... N") stores
  acf_state `redirect_limits[zone]`, recounts foreign rules, cuts the list (priority order) and syncs once more ->
  status `limited` with a plain message kept in acf_state `redirect_rules.zones[<id>].error` (rendered after reload).
  Without a number: `failed` with Cloudflare's text. Single Redirects field names UNVERIFIED (`from_value.status_code`,
  `target_url.value`, `preserve_query_string`); quota wording UNVERIFIED (FakeCloudflare `redirectLimit` mimics it).
- **Move log**: `DocumentEvents` (alias/parent change on save, move) calls `RedirectList::recordMove(oldUrl, id)` when
  the page was public before and after (`redirects.log_moves`). The target is stored as `[~id~]`: during the save
  `makeUrl()` still answers the old URL. Rows targeting the old URL are repointed to `[~id~]` (no chains); a row that
  resolves to its own address (moved back) is skipped as `loop`. Queues `redirects_sync` when redirect state exists.
  Only the document itself (descendants are not logged).
- **404 suggestions** skip addresses that 404 by design (`NotFoundSuggestions::ownPaths()`): every bypass registry source
  except the person's own list (manager, `/install`, package endpoints such as aAnalytics' `/_e`, which it names on
  `aCloudflare.CollectBypass`) and the `error_page` document, under every sLang prefix.
- **404 suggestions** (`Signals::notFoundReport`, rows read as `{path|url, hits|count, referrers|top_referrers}`):
  only paths passing `Sources::reason()`, minus redirected and dismissed (acf_state `redirect_suggestions_dismissed`).
  Accept -> plain insert into `s_redirects` (site_key `all`: sSeo matches only `all` without sMultisite; model events do not fire) when sSeo is available,
  else `acf_redirects` source `suggestion`. Routes: POST `/redirects/save` (`old`, `target`, `status`, `host?`),
  `/redirects/delete` (`id`), `/redirects/apply` (`zone?`), `/redirects/remove` (`confirm`),
  `/redirects/suggestion/accept` (`path`, `target`, `status`), `/redirects/suggestion/dismiss` (`path`). List changes
  queue `redirects_sync` (key `acloudflare:redirects`) once redirect state exists. TokenCheck probes `single_redirect`
  (GET of the phase entrypoint, 404 = granted), feature `redirects`.
- **Loopback URLs**: `UrlBuilder::absolute()` moves a full URL on localhost/127.x onto `purge.site_url` when that pins
  a non-local origin (console `makeUrl(full)` = http://localhost/..., the demo on localhost:8081); without the pin they
  are still dropped with a log line.
- **Demo** (`cloudflare:demo --seed`): writes the whole site override `core/custom/config/cms/settings/aCloudflare.php`
  (keeps other keys; sets `api.fake_api`, `token.file` = core/custom/acloudflare/demo-token when none, `purge.site_url`
  = https://example.com/ when empty, `queue.driver` = system), clears the core config snapshot
  (`EnvCacheLoader::invalidate`, 3.5.9+; config is cached in core/storage/cache/env.php, so a written override is
  invisible to other processes until then), maps `FakeCloudflare::ZONE_ID` (any other id answers 7003), turns real IP
  on, writes journal rows / places IP rules through `IpActions` / adds suggestions, then runs token check, doctor and
  analytics through the simulator. Refuses when a token exists and the real API is on, unless `--force`. Seeded ids in
  acf_state `demo_seed`; a re-run deletes only those (IP rows by the documentation IPs). FakeCloudflare keeps nothing
  between requests: rules/IP rules "exist" only in acf_state and our tables.
- **Docker/CI**: `docker.exe compose -f ci/compose.yaml run --rm test|build`, `bash ci/demo.sh` (curl checks used for
  C15: login, module page, document save via AJAX `a=5` in the body creates a `doc_save` row, spoofed
  `X-Forwarded-For`/`CF-Connecting-IP` from a non-Cloudflare peer leaves "Visitor IP now" unchanged). The manager
  needs `Accept-Language`, and POSTs need `Origin`/`Referer` (core CSRF referer check). A full CMS build carries sTask
  in core/vendor (ProviderTest allows it). `.sh` files are committed mode 755, LF.
- **Blade**: never mix `@php(...)` with `@php ... @endphp` blocks in one view (the inline form then swallows the file).
- **Tests**: `AcfTestCore::$deferred` records `deferAfterResponse()` callbacks (`runDeferred()` runs them),
  `AcfTestCore::$urls` answers `makeUrl()`, `events` is a real `Illuminate\Events\Dispatcher`. Fire CMS events as the core does:
  `events->dispatch('evolution.<Name>', [$params])`. The test `site_content` has id, parent, alias, type, published, deleted, contentType, cacheable, template, pagetitle, content;
  `site_templates`, `site_htmlsnippets`, `site_snippets`, `system_eventnames` exist with the scanned columns. Console detection
  asks the app (`AcfTestApp::$console`), never `PHP_SAPI`. Commands are run with `setLaravel($app)` + `run()`.

## Tests

The suite borrows an Evolution core's autoloader (no vendor dir here):

```
EVO_CORE_PATH_TEST=<core with dev deps> php $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage
```

Run it from the package directory (phpunit.xml is found from the cwd). Never run composer in the CMS checkout.
`tests/bootstrap.php` stubs `evo()` (`AcfTestCore`) and the application (`AcfTestApp`, records
`registerRoutingModule`); `tests/acf-helpers.php` (not `helpers.php`: Pest auto-loads `tests/Helpers.php`, which a case-insensitive Docker bind mount matches, and the functions would be declared twice) has `acfReset()` (fresh app, empty tables) and the minimal core tables.
`SupportTest` checks that every `aCloudflare::global.*` / `Lang::get('…')` / `$t('…')` key used in `src/`, `views/` and
migrations exists in `lang/en` (dynamic `tab_*`, `feature_*`, `state_*` keys: ManagerTest). `acfViews($app)` (acf-helpers.php)
builds a Blade factory to render the page.

## Conventions

English everywhere in code; docblocks say *why*; no commented-out code; `evo()` not `$modx`; user-visible strings go
through `aCloudflare::global.*` and only `lang/en/global.php` is edited during implementation.
