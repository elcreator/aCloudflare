# aCloudflare

aCloudflare helps Evolution CMS site owners get "APO for Evo" on Cloudflare's Free plan by caching anonymous HTML at the edge and purging exactly the pages a save changed.

[![Purge on document save](https://raw.githubusercontent.com/elcreator/videoassets/main/aCloudflare/02-purge-on-save.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aCloudflare/02-purge-on-save.mp4)

A cache rule caches HTML at Cloudflare's edge; when you save, move or publish a document, or change a layout, the site purges the affected URLs (parents, listings, old URLs) right after the response. Everything is managed in the **Cloudflare** module of the manager (Overview, Cache rules, Doctor, Security, Analytics, Redirects) and in `php artisan cloudflare:*` commands.

## Features

**Speed**
- Edge HTML cache rule with exclusions for the manager, sessions and package endpoints: [Purge and cache rule](docs/purge-and-cache.md#html-cache-rule)
- Precise purge on save, from the command line, and for other packages via events: [Purge](docs/purge-and-cache.md)
- Edge redirects (Single Redirects): [Redirects](docs/doctor-and-redirects.md#edge-redirects)
- cfImage, Image Transformations with a local WebP fallback: [Images](docs/images.md)

**Safety**
- Real visitor IP from `CF-Connecting-IP`, believed only from Cloudflare addresses: [Real IP](docs/real-ip.md)
- Settings doctor with one-click fixes and a template scan: [Doctor](docs/doctor-and-redirects.md#settings-doctor)
- Turnstile for the manager login and forms, WAF templates, panic button, IP blocking for [aAnalytics](https://github.com/elcreator/aAnalytics): [Security](docs/security.md)
- Origin hardening kit (nginx, Apache, firewall, Authenticated Origin Pulls): [Security](docs/security.md#origin-hardening-kit)

**Insight**
- Edge analytics in a dashboard widget and a module tab: [Integrations](docs/integrations.md#contract-with-aanalytics)

[![Settings doctor](https://raw.githubusercontent.com/elcreator/videoassets/main/aCloudflare/05-settings-doctor.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aCloudflare/05-settings-doctor.mp4)

## Requirements

- PHP 8.3+, Evolution CMS 3.5.2+
- A Cloudflare zone on any plan (Free is the target) with the site's DNS records proxied.

Optional, detected at run time: sMultisite, sTask, eMCP, aAnalytics, sSeo ([Integrations](docs/integrations.md)).

## Install

```sh
cd core
php artisan package:installrequire elcreator/acloudflare "*"
php artisan migrate
```

This creates the tables `acf_purge_jobs`, `acf_ip_actions`, `acf_state`, `acf_redirects` and the permissions `acloudflare` (use the module) and `acloudflare_manage` (change anything), granted to administrators.

## Quick start

In the **Cloudflare** module:

1. **Overview**: create an API token with one of the buttons, paste it and save ([token permissions](docs/configuration.md#api-token-and-permissions)).
2. **Overview -> Zones**: the zone ids are filled in from your account; check them.
3. **Cache rules**: preview and apply the HTML cache rule.
4. **Doctor**: run it and apply the fixes you agree with.
5. Behind Cloudflare without server-level `real_ip`: turn on the real visitor IP ([details](docs/real-ip.md)).

Keep a queue worker (`php core/artisan system:task-worker`) and the scheduler cron running: [Background jobs](docs/configuration.md#background-jobs).

```sh
php artisan cloudflare:purge --url=/news/
php artisan cloudflare:rules --apply
php artisan cloudflare:status
```

## Documentation

- [Configuration, API token, background jobs](docs/configuration.md)
- [Purge and the HTML cache rule](docs/purge-and-cache.md)
- [Real visitor IP](docs/real-ip.md)
- [Security: blocking, Turnstile, origin hardening](docs/security.md)
- [Images (cfImage)](docs/images.md)
- [Settings doctor and edge redirects](docs/doctor-and-redirects.md)
- [Integrations and the aAnalytics contract](docs/integrations.md)
- [Free plan limits](docs/limits.md)
- [Demo and CI](docs/demo-and-ci.md)

## Videos

Demo clips (Cloudflare is simulated): [docs/videos.md](docs/videos.md).

## License

GPL-3.0-or-later. See [LICENSE](LICENSE).
