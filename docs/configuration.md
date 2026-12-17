# Configuration

## Configuration

Defaults are in `config/aCloudflare.php`. Override them in `core/custom/config/cms/settings/aCloudflare.php`. The
override replaces whole top-level keys, so repeat every key of a section you change.

## API token and permissions

Paste the token on the module's **Overview** tab (*Save a token*). It is written to `core/custom/acloudflare/.token`
(mode 600), **never** to the database; `token.file` names another path, outside the web root or under `core/custom/`.
`CLOUDFLARE_API_TOKEN` in `core/custom/.env` works too and wins over the file. Create a scoped **API token**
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
