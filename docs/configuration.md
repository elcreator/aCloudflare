# Configuration

## Configuration

Defaults are in `config/aCloudflare.php`. Override them in `core/custom/config/cms/settings/aCloudflare.php`. The
override replaces whole top-level keys, so repeat every key of a section you change.

## API token and permissions

Paste the token on the module's **Overview** tab (*Save a token*). It is written to `core/custom/acloudflare/.token`
(mode 600), **never** to the database; `token.file` names another path, outside the web root or under `core/custom/`.
`CLOUDFLARE_API_TOKEN` in `core/custom/.env` works too and wins over the file. Use a scoped **API token**, never the
Global API Key, limited to the site's zone.

The **Create a token** buttons on the page open Cloudflare's form with the permissions filled in. Cloudflare skips rows
it does not recognize without a warning, so compare the form with the table and add what is missing by hand (the rows
marked `*` may need it).

Nothing is mandatory: a missing permission only turns its own feature off.

When Cloudflare refuses an action for lack of a permission, the page names the row and shows **Edit the token in
Cloudflare** (the token list: open the token's menu, *Edit*, *+ Add more*, save). Editing keeps the token value, so
nothing has to be pasted again; back on the module's tab the token is checked again by itself. Rows the check found
missing get the same link in the table.

| Token permission | Set | What it gives |
| --- | --- | --- |
| Zone -> Zone -> Read | minimal | Finds the zone ids (else type them in) |
| Zone -> Cache Purge -> Purge | minimal | Purge on save, manual purge |
| Zone -> Cache Rules -> Edit `*` | minimal | HTML cache rule (Edit includes Read) |
| Zone -> Zone Settings -> Edit | extended | Settings doctor and its fixes, panic button, hotlink and email switches (Read: report only) |
| Zone -> Analytics -> Read | extended | Edge analytics, widget |
| Zone -> Firewall Services -> Edit | extended | IP blocking (aAnalytics, Security tab) |
| Zone -> Zone WAF -> Edit `*` | extended | WAF templates, login rate limit |
| Zone -> Single Redirect -> Edit `*` | extended | Edge redirects |
| Zone -> Bot Management -> Edit `*` | extended | Bot Fight Mode and AI bots switches (not probed) |
| Account -> Account Settings -> Edit `*` | by hand only | Web Analytics (RUM) switch (not probed). Also covers account members: better switch it on in the dashboard |

The token check verifies the token and probes each permission without changing anything (the purge probe sends an
empty file list, which Cloudflare refuses as invalid). It cannot tell Edit from Read.

## Zones

Saving or checking the token also looks for the zones of sites that have none, as does **Find zones**: a zone serves its
domain and every subdomain. Ids already set are left alone. With sMultisite every domain may sit in its own zone (even
in another Cloudflare account, as long as the token can see it): a site that only inherits the default zone gets its own
when the default zone serves another domain. Sites without any zone are listed on the Overview tab. Without *Zone Read*, type the id in: Cloudflare dashboard ->
the domain -> Overview -> API -> *Zone ID*.

## Background jobs

Purges caused by a save run right after the response. Retries and long jobs go to a queue. Keep one of these running:

- `php core/artisan system:task-worker` (the CMS task queue, the default), or
- `php core/artisan stask:worker` when sTask is installed,

plus the scheduler cron line `* * * * * cd /path/to/core && php artisan schedule:run`.
