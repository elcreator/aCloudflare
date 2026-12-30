---
name: acloudflare
description: Operates the Cloudflare side of an Evolution CMS site through aCloudflare eMCP tools - connection status, purging stale pages from the edge cache, previewing and applying the HTML cache rule, and Under Attack mode. Use for "the page still shows old content", "is the site cached by Cloudflare" or an ongoing attack. Do NOT use for DNS, Workers or other Cloudflare dashboard settings.
license: MIT
compatibility: Evolution CMS 3.5.2+ with evolution-cms/emcp and elcreator/acloudflare installed; an MCP client connected to the site's eMCP server
metadata:
  version: "1.0.0"
  author: Artur Kyryliuk <mail@artur.work>
  tags:
    - evolution-cms
    - mcp
    - cloudflare
    - cache
    - security
  package: elcreator/acloudflare
---

# aCloudflare via eMCP

## Purpose

aCloudflare connects an Evolution CMS site to its Cloudflare zones. The tools show
what is connected, remove stale pages from the edge cache, preview or apply the
rule that lets the edge cache HTML, and raise the security level during an attack.
Every call acts as the manager who owns the eMCP token.

## When to Use

Use when a page still shows old content after an edit, when the user asks whether
Cloudflare caches the site and which requests it skips, when the cache rule is out
of date, or when the site is under attack right now.

Do NOT use for DNS records, Workers, certificates, the API token or the zone map
(an administrator sets those in the **Cloudflare** module), for visitor reports
(use the `aanalytics` skill) or for editing documents (use `evolution-cms-mcp`).

## Prerequisites

- The site is connected as described in the `evolution-cms-mcp` skill and
  `tools/list` contains `cloudflare.*` tools.
- `cloudflare.status` needs the manager permission `acloudflare`; every change needs
  `acloudflare_manage`. The tools are listed without them and answer `forbidden`.
- `cloudflare.purge` and `cloudflare.rules.sync` (its preview too) need write tools
  enabled in **Tools → MCP settings** and the `mcp:write` scope.
- `cloudflare.under_attack` also needs destructive tools and `mcp:destructive`. It is
  hidden while destructive tools are off.
- When only `evo.tools.*` are listed, the connection is compact (`/mcp/compact`): the tools
  named here are operations. `evo.tools.search` with `{"package": "acloudflare", "detail": "names"}` lists
  them, with `{"names": ["<operation>"]}` it gives the schema; call each through the `gateway` it
  names, with the arguments shown here.

## Instructions

1. **Start with `cloudflare.status`.** Check `token.configured`, `check` (what the
   token may do), `zones` (host to zone map), `html_cache_rule` and `recent_purges`.
   It reads stored results and never calls Cloudflare, so `check` can be old: see
   `checked_at`.
2. **Purge only what is stale.** Saving a document already purges it and its
   parents. Purge by hand when a page still shows old content: `document` for one
   page, `urls` for exact addresses (at most 500). `document` wins when both are sent.
3. **An exact URL is one copy.** `?page=2` or `site.css?v=3` are cached separately;
   name each one. No tool purges the whole zone or a prefix on request.
4. **Read the outcome.** A purge returns `outcomes` with `done`, `failed` or `queued`
   per zone, and `failed` as a count. `queued` is not done: check `recent_purges`
   later. A note can say the purge was escalated to the whole zone; tell the user.
5. **Preview the cache rule before applying.** Call `cloudflare.rules.sync` without
   `apply`, explain `not_cached`, `suggested` and `uncached_pages`, and apply only
   after the user agreed. Only the package's own rules change; rules people made in
   the dashboard are left alone.
6. **Under Attack mode is for a real attack.** Every visitor gets a browser
   challenge; API clients, payment webhooks and monitors may fail. Say so, agree on
   the duration, and wait for an explicit yes. `level: "high"` is the milder choice.

## Tools

| Tool | Kind | Key arguments |
|---|---|---|
| `cloudflare.status` | read | `jobs` (recent purges, 1-50, default 10) |
| `cloudflare.purge` | write | `urls` (URLs or site paths) with optional `host`, or `document` (id) |
| `cloudflare.rules.sync` | write | `apply` (default false: preview), `zone` |
| `cloudflare.under_attack` | destructive | `enabled` (default true), `level` (`under_attack`, `high`), `hours`, `zone` |

`zone` is a Cloudflare zone id (32 hex characters) from `cloudflare.status`; without
it the call covers every mapped zone. `hours` defaults to the site's setting (6) and
is capped by it (72).

## Examples

### "The page still shows the old text"

1. `cloudflare.status` `{"jobs": 10}`: is the zone mapped, did the last purge fail?
2. Purge the page:

```json
{"name": "cloudflare.purge", "arguments": {"document": 12}}
{"name": "cloudflare.purge", "arguments": {"urls": ["/news/", "/news/?page=2"]}}
```

3. Still old after `done`: the copy is in the browser or in Evo's own cache
   (`evo.write.cache.clear`), not at the edge.

### "Let Cloudflare cache the pages"

1. `cloudflare.rules.sync` `{}` and summarise per zone: `active`, `current`, what is
   not cached and why.
2. After the user agrees: `cloudflare.rules.sync` `{"apply": true}`. Report `status`
   per zone: `changed`, `unchanged` or `failed` with its `error`.

### The site is under attack

1. Agree on level and hours, then
   `cloudflare.under_attack` `{"level": "under_attack", "hours": 2}`.
2. Report `status` (`engaged` or `extended`) and `until`: the previous level comes
   back by itself then.
3. To end it earlier: `cloudflare.under_attack` `{"enabled": false}`. `changed` means
   a person set another level meanwhile and it was kept.

## Limitations

- No tool changes the API token, zone map, firewall rules, blocked IPs, redirects or
  the settings doctor; those are in the **Cloudflare** module.
- Files changed outside the CMS (SFTP, a deploy) are not purged by themselves.
- The automatic return from Under Attack mode needs the site's scheduler.

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| No `cloudflare.*` tools | aCloudflare or eMCP missing, or `mcp.enabled` off | Install or enable it |
| Only `cloudflare.under_attack` missing | Destructive tools are off | Enable them in MCP settings |
| `forbidden` | Manager lacks `acloudflare` / `acloudflare_manage` | Ask an administrator to grant it |
| HTTP `403` `tool_denied` / `scope_denied` | Write or destructive tools off, or the token lacks the scope | Enable them; recreate the token with the scope |
| Error on `urls`, `document`, `host`, `zone`, `level` or `hours` | Bad argument; the message names it | Use a full URL or a path starting with `/`, an existing document, a listed zone |
| `read_only` per zone | The API token may not change that setting | An administrator extends the token's permissions |
| `nothing` from `enabled: false` | No zone is in Under Attack mode through aCloudflare | Nothing to undo |
