# aCloudflare

> Draft. The package is being built; this file describes where it is heading and what works today.

Connect an **Evolution CMS 3.5+** site to Cloudflare with what the **Free plan** offers. The idea in one line:
*"APO for Evo"*. A cache rule caches HTML at the edge, and the site purges exactly the pages a save changed.

## Status

The package installs; purging works from the command line (below), not yet on document saves:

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

## License

GPL-3.0-or-later. See [LICENSE](LICENSE).
