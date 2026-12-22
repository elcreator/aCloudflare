# Integrations and the aAnalytics contract

## Integrations

All soft: detected with `class_exists` / table checks, never required.

- **sMultisite**: one zone per site, purge URLs built per domain.
- **sTask**: runs the package's jobs instead of the CMS task worker (`queue.driver`).
- **eMCP**: tools `cloudflare.status`, `cloudflare.purge`, `cloudflare.rules.sync` and, when eMCP has destructive
  tools, `cloudflare.under_attack`. A manager sees only the tools their permissions allow. The agent skill is [`skills/acloudflare/SKILL.md`](../skills/acloudflare/SKILL.md).
- **sCommerce**: product/category saves purge their pages, the categories by prefix with every facet and page
  ([purge-and-cache.md](purge-and-cache.md#products-facets-and-pages)); checkout can require Turnstile.
- **sSeo**: redirects go to the edge; a changed URL purges the old one.
- **aDataForSeo**, **aIMage**: their changes purge the affected pages (event names are proposals upstream).
- **aSocial**, **FormLister**, **aLatteX**, **sGallery**, **DocLister**: Turnstile and cfImage entry points.
- Cache rule exclusions for sCommerce, aSocial, sMultisite, aMount, sApi, eMCP, aFina and aVoucher endpoints.

## Contract with aAnalytics

aCloudflare binds `acloudflare.edge` (contract version 1, see [Security](security.md)) and listens to the string events
`aAnalytics.ThreatDetected` (`{ip, recommended: block|challenge|observe, score, kinds, ttl}`; `observe` is ignored)
and `aAnalytics.ThreatCleared` (`{ip}`). It reads, when bound, `aanalytics.signals` for `humanPageviews`, `actorScore` (verified bots are never
blocked), `vitalsSummary` and `notFoundReport`. It fires `aCloudflare.IpActioned`, `aCloudflare.Purged` and
`aCloudflare.UnderAttack`. `edgeStats($from, $to, ?$host)` answers zone-wide edge figures (`requests`, `cached_requests`,
`uncached_requests`, `bytes`, `cached_bytes`, `threats`, `page_views`, `cache_ratio`, `bandwidth_ratio`, hourly up to
72 h, else daily) from the GraphQL Analytics API; on the front end it answers from the cache only (null on a miss).
