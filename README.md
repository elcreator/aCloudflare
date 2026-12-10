# aCloudflare

> Draft. The package is being built; this file describes where it is heading and what works today.

Connect an **Evolution CMS 3.5+** site to Cloudflare with what the **Free plan** offers. The idea in one line:
*"APO for Evo"*. A cache rule caches HTML at the edge, and the site purges exactly the pages a save changed.

## Status

The package installs and does nothing visible yet:

- the database tables (`acf_purge_jobs`, `acf_ip_actions`, `acf_state`) and the permissions `acloudflare` and
  `acloudflare_manage` (granted to administrators);
- a placeholder **Cloudflare** module in the manager;
- the background queue (the CMS task worker, or sTask when installed).

Purge on change, real visitor IPs, cache rules, a settings doctor, analytics and security tools come next.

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

## License

GPL-3.0-or-later. See [LICENSE](LICENSE).
