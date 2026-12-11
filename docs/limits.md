# Free plan limits

## Free plan limits

The package is built for the Free plan and never assumes a higher one. What that means:

- Purge by URL only (no tags, prefixes or hosts); about 30 URLs per call. Larger purges fall back to Purge Everything.
- A handful of cache, custom (WAF) and redirect rules per zone, one rate-limiting rule with a fixed 10 s period; no
  regex (`matches`) in expressions. Limits are learned from Cloudflare's own errors, never hardcoded.
- Analytics cover short ranges (adaptive datasets: about one day of paths); no Logpush.
- Image Transformations have a monthly free quota (`images.free_quota`, estimated, not read from the API).
- No APO, no Cache Reserve, no Bulk Redirects without account permissions.

Names of some endpoints and fields could not be checked against a live zone and are marked UNVERIFIED in the code.
