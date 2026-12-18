# Settings doctor and edge redirects

## Settings doctor

The Doctor tab (and `php artisan cloudflare:doctor [--fix=<key> --zone=<id> [--value=<value>]]`) compares the zone's settings with what
suits an Evo site (SSL Full/Strict, Always Use HTTPS, minimum TLS, HTTP/3, 0-RTT, Early Hints, Brotli, browser cache
TTL "respect origin", Rocket Loader off, Smart Tiered Cache, ...). Reading sends GETs only; nothing changes until you
press a fix. SSL moves one step at a time (Flexible -> Full -> Strict; Strict needs a valid origin certificate).
Every setting the token may edit also has a list of the values Cloudflare accepts, so you can switch it back or pick
another value (for example a Browser Cache TTL of 4 hours); the doctor then marks it as differing from the
recommendation and offers the recommended value again.

It also scans templates, chunks and documents for things that break an edge-cached page (`[!uncached!]` calls, CSRF
tokens, snippets that redirect; a page printing a CSRF token gets the advice to serve the token by script instead), checks the origin (http -> https redirect, `Set-Cookie` on anonymous pages, mixed
content, the origin certificate, real IP, worker mode) and links each finding to a server snippet.

## Edge redirects

The Redirects tab turns redirects into Cloudflare Single Redirects, so they are answered at the edge: the package's own
list, sSeo's `s_redirects`, URLs of moved documents (logged automatically) and published weblinks.
`php artisan cloudflare:redirects --preview | --apply [--queue] | --remove`. When the zone's rule quota is reached,
the list is cut by priority and the page says so. 404 suggestions come from aAnalytics when it is installed;
`/install`, the manager, package endpoints (such as the aAnalytics beacon) and the 404 page itself are left out.
