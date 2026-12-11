# AGENTS.md - aCloudflare

Context file for AI coding agents. Package `elcreator/acloudflare`, namespace `Elcreator\aCloudflare\` -> `src/`,
PHP 8.3+, an **Evolution CMS 3.5.2+** plugin (`evolutioncms-plugin`). It connects a site to Cloudflare on the Free
plan ("APO for Evo": edge-cached HTML purged on content change). `docs/ROADMAP.md` is the maintainer's working
notes, kept outside git; when it is absent, the code, its docblocks and this file are what you have.

## Layout

```
config/aCloudflare.php       merged under cms.settings.aCloudflare (site override: core/custom/config/cms/settings/aCloudflare.php)
database/migrations/         acf_purge_jobs, acf_ip_actions, acf_state; permissions acloudflare, acloudflare_manage
lang/en/global.php           the only locale; other locales are produced by a translator afterwards
views/                       page.blade.php (placeholder), denied.blade.php
src/early.php                composer autoload.files: runs before the CMS; nothing from Illuminate or evo() here
src/aCloudflareServiceProvider   register(): config + task type. boot(): migrations/lang/views, sTask worker, module
src/Http/routes.php          module routes (relative to the module group; `mgr` middleware already applied)
src/Http/Controllers/        PageController (placeholder page)
src/Queue/                   Dispatcher, Queue, SystemQueue (CMS task queue), STaskQueue (sTask), Job, Jobs
src/Console/JobHandler       the `acloudflare.job` system task handler (file-guarded on the core interface)
src/Workers/JobWorker        sTask worker (file-guarded: only exists when sTask exists)
src/Support/                 Config, Lang
tests/                       Pest, borrowed core autoloader, in-memory SQLite built by the real migrations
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

## Tests

The suite borrows an Evolution core's autoloader (no vendor dir here):

```
EVO_CORE_PATH_TEST=<core with dev deps> php $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage
```

Run it from the package directory (phpunit.xml is found from the cwd). Never run composer in the CMS checkout.
`tests/bootstrap.php` stubs `evo()` (`AcfTestCore`) and the application (`AcfTestApp`, records
`registerRoutingModule`); `tests/helpers.php` has `acfReset()` (fresh app, empty tables) and the minimal core tables.
`SupportTest` checks that every `aCloudflare::global.*` key used in `src/`, `views/` and migrations exists in `lang/en`.

## Conventions

English everywhere in code; docblocks say *why*; no commented-out code; `evo()` not `$modx`; user-visible strings go
through `aCloudflare::global.*` and only `lang/en/global.php` is edited during implementation.
