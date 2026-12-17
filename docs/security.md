# Security: blocking, Turnstile, origin hardening

## Edge blocking for other packages (aAnalytics)

aCloudflare binds `acloudflare.edge` in the container (contract version 1): `isProxiedRequest()`,
`htmlEdgeCached(?host)`, `visitorCountry()` (`CF-IPCountry`), `canBlock()`, `blockIp(ip, mode, note, ttl)`,
`unblockIp(ip)` and `edgeStats(...)`. Callers check `app()->bound('acloudflare.edge')` and `contractVersion()` first.

Blocks and challenges are Cloudflare IP Access Rules (token permission *Zone -> Firewall Services -> Edit*), one per
mapped zone, with an expiry kept locally: `php artisan cloudflare:expire` runs every five minutes from the scheduler
and deletes the rules that are due.

Nothing is blocked automatically until `security.auto_respond` is `challenge` or `block`. Until then threats reported
by aAnalytics (`aAnalytics.ThreatDetected`) are only listed as suggestions. Cloudflare's own ranges, private
addresses, the server's own addresses, `security.allowlist` and verified search engine crawlers are never blocked, and
every automatic rule expires (`security.default_ttl`, at most `security.max_ttl`). Each placed or lifted rule fires
`aCloudflare.IpActioned` (`{ip, mode, ttl, note, source}`; `mode` is `unblock` when a rule is lifted).

## Turnstile

[Cloudflare Turnstile](https://developers.cloudflare.com/turnstile/) (free, no picture puzzles) protects the manager
login once a site key and a secret key exist. Without keys nothing changes. Create a widget in the Cloudflare
dashboard, then either put the keys in `core/custom/.env`:

```env
CLOUDFLARE_TURNSTILE_SITE_KEY=0x4AAAA...
CLOUDFLARE_TURNSTILE_SECRET_KEY=0x4AAAA...
```

or save them from the module's Security tab. They go to `core/custom/acloudflare/.turnstile.json` (mode 600;
`turnstile.keys_file` names another path), never to the database. `turnstile.test_keys` (`pass`, `fail`, `challenge`) uses Cloudflare's dummy keys for
CI and demos.

The manager login check is a login pipe added to `cms.auth.pipeline.login`. When Cloudflare cannot be reached,
`turnstile.fail_open` (on by default) lets the login through and writes a log line, so a Cloudflare outage cannot
lock you out of the manager. With Turnstile on, turn off the core image captcha (`use_captcha`). The doctor reminds
you.

Other forms: put the widget in the form, then check it on the server.

- Widget: ``[[cfTurnstile? &action=`contact`]]``, Blade `@turnstile('contact')`, or `{turnstile}` with aLatteX.
- FormLister: `'cf-turnstile-response' => ['custom' => ['function' => '\Elcreator\aCloudflare\Security\FormListerRule::validate', 'message' => '...']]`.
- aSocial: `turnstile.forms.asocial = true` checks its password sign-in form. Social callbacks are never checked.
- sCommerce: `turnstile.forms.scommerce = true` adds a rule to checkout and quick order through
  `sCommerce.CheckoutValidationRules`.

## Origin hardening kit

`php artisan cloudflare:server --nginx | --apache | --firewall[=nftables|ufw|iptables] | --aop` prints server
config: the nginx `real_ip` list with a `default_server` that rejects unknown names, Apache `mod_remoteip`, firewall
rules that allow ports 80/443 only from Cloudflare (with a refresh script and a systemd timer), and Authenticated
Origin Pulls. Nothing is applied for you: run what you need as root. The doctor links each finding to the snippet
that fixes it and reports the origin certificate (Cloudflare Origin CA or public, expiry, host, SSL mode).
