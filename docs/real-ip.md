# Real visitor IP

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
