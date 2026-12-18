@php
    $t = static fn (string $key, array $replace = []) => \Elcreator\aCloudflare\Support\Lang::get('aCloudflare::global.' . $key, $replace);
    $token = $d['token'];
    $check = $d['check'];
    $site = $d['site'];
    $manage = (bool) $d['may_manage'];
    $json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $state = static fn ($value) => $value === true ? 'yes' : ($value === false ? 'no' : 'unknown');
@endphp
<!DOCTYPE html>
<html lang="en" class="{{ $theme['classes'] }}" data-theme="{{ $theme['theme'] }}" data-theme-mode="{{ $theme['mode'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $t('module_title') }}</title>
    @if ($evoUi)
        @include('evo::partials.assets')
    @endif
    <style>
        {{-- body.acf, not .acf: evo-ui's `.evo-ui-page body` sets text and background and would win otherwise.
             Its `height: 100%` is undone too, or the bottom padding ends up behind the content.
             The mode comes from the server and is kept up to date by evo-ui's script. --}}
        body.acf {
            color-scheme: light;
            --acf-bg: #f5f6f8; --acf-card: #fff; --acf-text: #1f2933; --acf-soft: #52606d; --acf-muted: #6b7785;
            --acf-line: #e1e4e8; --acf-row: #eef0f2; --acf-edge: #c3c9d0; --acf-input: #fff; --acf-button: #fff; --acf-chip: #e4e7eb;
            --acf-yes-bg: #d5f5e3; --acf-yes: #1e5c34; --acf-no-bg: #fbe3e1; --acf-no: #8a271e; --acf-warn-bg: #fff3cd; --acf-warn: #5c4400;
            --acf-track: #fde3cc;
        }
        body.acf[data-theme-mode="dark"] {
            color-scheme: dark;
            --acf-bg: var(--evo-ui-bg, #212328); --acf-card: var(--evo-ui-surface, #2a2e36); --acf-text: var(--evo-ui-text, #e4e6ea);
            --acf-soft: #b6bcc6; --acf-muted: #a0a7b2;
            --acf-line: var(--evo-ui-border, #414449); --acf-row: #3a3f49; --acf-edge: #565d69; --acf-input: var(--acf-card); --acf-button: #3a404b; --acf-chip: #454b57;
            --acf-yes-bg: #1f4a30; --acf-yes: #b5ecc8; --acf-no-bg: #5c2522; --acf-no: #ffd0cb; --acf-warn-bg: #54430f; --acf-warn: #ffe7a3;
            --acf-track: #5d3d1f;
        }
        body.acf { font: 14px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--acf-text); margin: 0; padding: 16px 20px; background: var(--acf-bg); box-sizing: border-box; height: auto; min-height: 100vh; }
        .acf h1 { font-size: 20px; margin: 0 0 12px; }
        .acf h2 { font-size: 15px; margin: 0 0 10px; }
        .acf-tabs { display: flex; gap: 2px; border-bottom: 1px solid var(--acf-line); margin-bottom: 16px; flex-wrap: wrap; }
        .acf-tabs button { border: 0; background: none; padding: 8px 14px; cursor: pointer; font: inherit; color: var(--acf-soft); border-bottom: 2px solid transparent; }
        .acf-tabs button[aria-selected="true"] { color: var(--acf-text); border-bottom-color: #f38020; font-weight: 600; }
        .acf-panel[hidden] { display: none; }
        .acf-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 16px; }
        .acf-card { background: var(--acf-card); border: 1px solid var(--acf-line); border-radius: 6px; padding: 14px 16px; min-width: 0; overflow-wrap: break-word; }
        .acf-wide { grid-column: 1 / -1; }
        .acf dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 12px; margin: 0; }
        .acf dt { color: var(--acf-soft); }
        .acf dd { margin: 0; word-break: break-word; }
        .acf table { width: 100%; border-collapse: collapse; }
        .acf th, .acf td { text-align: left; padding: 5px 6px; border-bottom: 1px solid var(--acf-row); vertical-align: top; }
        .acf th { color: var(--acf-soft); font-weight: 600; }
        .acf pre { white-space: pre-wrap; word-break: break-all; background: var(--acf-bg); padding: 8px; border-radius: 4px; margin: 0 0 10px; }
        .acf .acf-snippet pre { max-height: 360px; overflow: auto; margin-top: 6px; }
        .acf code { font-family: ui-monospace, Consolas, monospace; font-size: 12.5px; }
        .acf textarea, .acf input[type=text], .acf input[type=password] { width: 100%; box-sizing: border-box; font: inherit; padding: 6px 8px; color: var(--acf-text); background: var(--acf-input); border: 1px solid var(--acf-edge); border-radius: 4px; }
        .acf select, .acf input[type=number] { font: inherit; padding: 5px 6px; color: var(--acf-text); background: var(--acf-input); border: 1px solid var(--acf-edge); border-radius: 4px; }
        .acf textarea { min-height: 80px; font-family: ui-monospace, Consolas, monospace; font-size: 12.5px; }
        .acf form > input + input { margin-top: 8px; }
        .acf .acf-row { display: flex; gap: 8px; align-items: center; margin-top: 8px; flex-wrap: wrap; }
        .acf button.acf-btn { font: inherit; padding: 6px 12px; border-radius: 4px; border: 1px solid var(--acf-edge); color: var(--acf-text); background: var(--acf-button); cursor: pointer; }
        .acf button.acf-primary { background: #bf5300; border-color: #bf5300; color: #fff; }
        .acf button.acf-danger { background: #c0392b; border-color: #c0392b; color: #fff; }
        .acf button:disabled { opacity: .55; cursor: not-allowed; }
        .acf .acf-muted { color: var(--acf-muted); }
        .acf .acf-row > span { min-width: 0; }
        .acf [data-acf-permissions] .acf-badge { white-space: nowrap; }
        .acf .acf-perm-name { display: inline; padding: 0; margin: 0; border: 0; background: none; color: inherit; font: inherit; font-weight: 700; cursor: copy; text-decoration: underline dotted; text-underline-offset: 3px; }
        .acf .acf-perm-name svg { width: 0.95em; height: 0.95em; margin-left: 3px; vertical-align: -0.1em; opacity: 0.7; }
        .acf .acf-perm-name:hover svg, .acf .acf-perm-name:focus-visible svg { opacity: 1; }
        .acf .acf-perm-name.acf-copied { text-decoration-style: solid; }
        .acf .acf-perm-scope { font-weight: 400; }
        .acf .acf-perm-fix { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 4px; }
        .acf .acf-message .acf-row { margin-top: 6px; }
        .acf .acf-badge { display: inline-block; padding: 1px 7px; border-radius: 10px; font-size: 12px; color: var(--acf-text); background: var(--acf-chip); }
        .acf .acf-yes, .acf .acf-done { background: var(--acf-yes-bg); color: var(--acf-yes); }
        .acf .acf-no, .acf .acf-failed { background: var(--acf-no-bg); color: var(--acf-no); }
        .acf .acf-unknown, .acf .acf-queued, .acf .acf-running { background: var(--acf-warn-bg); color: var(--acf-warn); }
        .acf .acf-notice { padding: 8px 12px; border-radius: 4px; margin: 0 0 12px; background: var(--acf-warn-bg); color: var(--acf-warn); }
        .acf .acf-error { background: var(--acf-no-bg); color: var(--acf-no); }
        .acf .acf-ok { background: var(--acf-yes-bg); color: var(--acf-yes); }
        .acf .acf-message[hidden] { display: none; }
        .acf h3 { font-size: 13.5px; margin: 14px 0 6px; }
        .acf .acf-rule-list table { margin-bottom: 6px; }
        .acf .acf-rule-list td:last-child { width: 1%; white-space: nowrap; text-align: right; }
        .acf .acf-rule-list input[data-acf-filter] { margin: 0 0 6px; }
        .acf button.acf-part { padding: 1px 8px; font-weight: 600; min-width: 34px; }
        .acf a.acf-btn { display: inline-block; padding: 6px 12px; border-radius: 4px; border: 1px solid var(--acf-edge); color: var(--acf-text); background: var(--acf-button); text-decoration: none; }
        .acf .acf-steps { margin: 0; padding-left: 20px; }
        .acf .acf-steps li { margin-bottom: 10px; }
        .acf .acf-tag { display: inline-block; margin-left: 4px; padding: 0 5px; border-radius: 3px; font-size: 11px; background: var(--acf-chip); color: var(--acf-text); }
    </style>
</head>
<body class="acf {{ $theme['classes'] }}" data-theme="{{ $theme['theme'] }}" data-theme-mode="{{ $theme['mode'] }}" data-base-url="{{ $baseUrl }}" data-csrf="{{ $csrf }}"@if ($manage) data-acf-manage @endif>
<h1>{{ $t('module_title') }}</h1>

<div id="acf-message" class="acf-notice acf-message" role="status" hidden></div>

@if ($d['fake_api'])
    <p class="acf-notice">{{ $t('page_fake_api') }}</p>
@endif

@if ($d['layout_pending'] !== [])
    <div class="acf-notice" id="acf-layout">
        {{ $t('page_layout_pending', ['count' => count($d['layout_pending'])]) }}
        @if ($manage)
            <span class="acf-row">
                <button type="button" class="acf-btn acf-danger" data-acf-everything>{{ $t('page_purge_everything') }}</button>
                <button type="button" class="acf-btn" data-acf-post="layout/dismiss">{{ $t('page_dismiss') }}</button>
            </span>
        @endif
    </div>
@endif

<nav class="acf-tabs" role="tablist">
    @foreach (['overview', 'rules', 'redirects', 'doctor', 'security', 'analytics'] as $tab)
        <button type="button" role="tab" data-acf-tab="{{ $tab }}" aria-selected="{{ $tab === 'overview' ? 'true' : 'false' }}">{{ $t('tab_' . $tab) }}</button>
    @endforeach
</nav>

<section class="acf-panel" data-acf-panel="overview">
    <div class="acf-grid">
        @if (!$d['setup']['token'] || !$d['setup']['zone'])
            <div class="acf-card acf-wide">
                <h2>{{ $t('setup_title') }}</h2>
                @include('aCloudflare::setup-steps')
            </div>
        @elseif ($d['setup']['unzoned'] !== [])
            <div class="acf-card acf-wide" data-acf-unzoned>
                <p class="acf-notice acf-error">{{ $t('zones_unzoned', ['hosts' => implode(', ', $d['setup']['unzoned'])]) }}</p>
                <div class="acf-row">
                    @if ($manage)
                        <button type="button" class="acf-btn acf-primary" data-acf-post="zones/detect">{{ $t('page_zones_detect') }}</button>
                    @endif
                    <a class="acf-btn" href="{{ $d['setup']['edit'] }}" target="_blank" rel="noopener noreferrer" data-acf-cloudflare>{{ $t('perm_edit_token') }}</a>
                </div>
                <p class="acf-muted">{{ $t('zones_unzoned_hint') }}</p>
            </div>
        @endif

        <div class="acf-card">
            <h2>{{ $t('page_connection') }}</h2>
            <dl>
                <dt>{{ $t('page_token') }}</dt>
                <dd>
                    @if ($token['configured'])
                        <code>{{ $token['masked'] }}</code>
                        <span class="acf-muted">({{ $token['source'] === 'env' ? $t('page_source_env') : $t('page_source_file') }})</span>
                    @else
                        <span class="acf-badge acf-no">{{ $t('cli_no_token') }}</span>
                    @endif
                </dd>
                <dt>{{ $t('page_check') }}</dt>
                <dd>
                    @if ($check === null)
                        <span class="acf-muted">{{ $t('page_check_none') }}</span>
                    @else
                        <span class="acf-badge {{ $check['ok'] ? 'acf-yes' : 'acf-no' }}">{{ $check['status'] !== '' ? $check['status'] : 'unknown' }}</span>
                        <span class="acf-muted">{{ date('Y-m-d H:i', $check['checked_at']) }}</span>
                        @if ($check['error'])
                            <div class="acf-muted">{{ $check['error'] }}</div>
                        @endif
                    @endif
                </dd>
                <dt>{{ $t('page_queue') }}</dt>
                <dd>{{ $d['queue']['driver'] ?? '-' }} @if ($d['queue']['error'])<span class="acf-muted">{{ $d['queue']['error'] }}</span>@endif</dd>
            </dl>
            <p class="acf-muted">{{ $t('page_ip_filter_hint', ['ip' => $d['server_addr'] !== '' ? $d['server_addr'] : '?']) }}</p>
            @if ($manage)
                <div class="acf-row"><button type="button" class="acf-btn" data-acf-post="token/check">{{ $t('page_check_now') }}</button></div>
            @endif
        </div>

        @if ($manage)
            <div class="acf-card">
                <h2>{{ $t('page_token_save') }}</h2>
                @if ($token['shadowed'])
                    <p class="acf-notice">{{ $t('page_token_shadowed') }}</p>
                @endif
                <form data-acf-form="token" data-acf-then="token/check" autocomplete="off">
                    <input type="password" name="token" autocomplete="new-password" aria-label="{{ $t('page_token') }}">
                    <div class="acf-row">
                        <button type="submit" class="acf-btn acf-primary">{{ $t('page_save') }}</button>
                        <span class="acf-muted">{{ $t('page_token_file', ['file' => $token['file']]) }}</span>
                    </div>
                </form>
            </div>
        @endif

        <div class="acf-card">
            <h2>{{ $t('page_zones') }}</h2>
            <form data-acf-form="zones">
                <table>
                    <thead><tr><th>{{ $t('page_site') }}</th><th>{{ $t('page_hosts') }}</th><th>{{ $t('page_zone_id') }}</th></tr></thead>
                    <tbody>
                    @foreach ($d['zones']['entries'] as $entry)
                        <tr>
                            <td><code>{{ $entry['key'] }}</code></td>
                            <td>{{ implode(', ', $entry['hosts']) }}</td>
                            <td>
                                @if ($manage)
                                    <input type="text" name="zones[{{ $entry['key'] }}]" value="{{ $entry['explicit'] }}" placeholder="{{ $entry['explicit'] === '' && $entry['zone_id'] !== '' ? $entry['zone_id'] . ' (' . $t('page_zone_inherited') . ')' : '' }}" maxlength="32" spellcheck="false">
                                @else
                                    <code>{{ $entry['zone_id'] !== '' ? $entry['zone_id'] : '-' }}</code>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                        <tr>
                            <td colspan="2" class="acf-muted">{{ $t('page_zone_default') }}</td>
                            <td>
                                @if ($manage)
                                    <input type="text" name="default" value="{{ $d['zones']['default'] }}" maxlength="32" spellcheck="false">
                                @else
                                    <code>{{ $d['zones']['default'] !== '' ? $d['zones']['default'] : '-' }}</code>
                                @endif
                            </td>
                        </tr>
                    </tbody>
                </table>
                @if ($manage)
                    <div class="acf-row">
                        <button type="submit" class="acf-btn">{{ $t('page_save') }}</button>
                        @if ($d['setup']['token'])
                            <button type="button" class="acf-btn" data-acf-post="zones/detect">{{ $t('page_zones_detect') }}</button>
                        @endif
                    </div>
                @endif
            </form>
            <p class="acf-muted">{{ $t('page_zones_hint') }}</p>
            <p class="acf-muted">{{ $d['zones']['file'] }}</p>
        </div>

        <div class="acf-card acf-wide" data-acf-permissions>
            <h2>{{ $t('page_features') }}</h2>
            <p>{{ $t('perm_intro') }}</p>
            @if ($d['setup']['missing'] !== [])
                <div class="acf-notice acf-error" data-acf-missing>
                    <p>{{ $t('perm_missing', ['rows' => implode(', ', $d['setup']['missing'])]) }}</p>
                    <div class="acf-row"><a class="acf-btn acf-primary" href="{{ $d['setup']['edit'] }}" target="_blank" rel="noopener noreferrer" data-acf-cloudflare>{{ $t('perm_edit_token') }}</a>@if ($manage) <button type="button" class="acf-btn" data-acf-post="token/check">{{ $t('page_check_now') }}</button>@endif</div>
                    <p class="acf-muted">{{ $t('perm_edit_how') }}</p>
                </div>
            @endif
            <table>
                <thead><tr><th>{{ $t('page_permission') }}</th><th>{{ $t('perm_gives') }}</th><th>{{ $t('perm_set') }}</th><th>{{ $t('page_check') }}</th></tr></thead>
                <tbody>
                @foreach ($d['setup']['permissions'] as $perm)
                    <tr data-acf-permission="{{ $perm['key'] }}">
                        <td><strong>{{ $perm['label'] }}</strong>@if (!$perm['sure'])&nbsp;*@endif</td>
                        <td>{{ $t('perm_' . $perm['key']) }}</td>
                        <td><span class="acf-badge">{{ $t('perm_set_' . $perm['set']) }}</span></td>
                        <td>
                            <span class="acf-badge acf-{{ $state($perm['granted']) }}">{{ $t($perm['probed'] ? 'state_' . $state($perm['granted']) : 'state_unprobed') }}</span>
                            @if ($perm['granted'] === false)
                                <div><a href="{{ $d['setup']['edit'] }}" target="_blank" rel="noopener noreferrer" data-acf-cloudflare>{{ $t('perm_add') }}</a></div>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <p class="acf-muted">{{ $t('perm_by_hand') }}</p>
            <p class="acf-muted">{{ $t('perm_read_only_probe') }}</p>
            <div class="acf-row">
                <a class="acf-btn" href="{{ $d['setup']['links']['minimal'] }}" target="_blank" rel="noopener noreferrer">{{ $t('setup_link_minimal') }}</a>
                <a class="acf-btn" href="{{ $d['setup']['links']['full'] }}" target="_blank" rel="noopener noreferrer">{{ $t('setup_link_full') }}</a>
            </div>
        </div>

        @if ($manage)
            <div class="acf-card">
                <h2>{{ $t('page_purge') }}</h2>
                <form data-acf-form="purge">
                    <textarea name="urls" placeholder="https://example.com/page&#10;/another-page" aria-label="{{ $t('page_purge_urls') }}"></textarea>
                    <div class="acf-row">
                        <button type="submit" class="acf-btn acf-primary">{{ $t('page_purge_urls') }}</button>
                        <button type="button" class="acf-btn acf-danger" data-acf-everything>{{ $t('page_purge_everything') }}</button>
                    </div>
                </form>
            </div>
        @endif

        <div class="acf-card">
            <h2>{{ $t('page_site_sees') }}</h2>
            <dl>
                <dt>{{ $t('page_peer') }}</dt>
                <dd><code>{{ $site['peer'] ?? '' }}</code>
                    @if (!empty($site['peer_is_cloudflare']))
                        <span class="acf-badge acf-yes">Cloudflare</span>
                    @elseif (!empty($site['upstream']))
                        <span class="acf-badge acf-yes">{{ $t('page_peer_upstream') }}</span>
                    @elseif (($site['header'] ?? '') !== '')
                        <span class="acf-badge acf-unknown">{{ $t('page_peer_proxy') }}</span>
                    @else
                        <span class="acf-badge">{{ $t('page_not_cloudflare') }}</span>
                    @endif
                </dd>
                <dt>CF-Connecting-IP</dt>
                <dd><code>{{ ($site['header'] ?? '') !== '' ? $site['header'] : '-' }}</code></dd>
                <dt>{{ $t('page_ip') }}</dt>
                <dd><code>{{ $site['ip'] ?? '' }}</code> ({{ $site['scheme'] ?? '' }})</dd>
                <dt>{{ $t('page_would_be') }}</dt>
                <dd><code>{{ $site['would_be']['ip'] ?? '' }}</code> ({{ $site['would_be']['scheme'] ?? '' }})</dd>
                <dt>{{ $t('page_ranges') }}</dt>
                <dd>{{ $site['ranges_source'] ?? '' }} {{ $site['ranges_updated'] ?? '' }}</dd>
            </dl>
            @if (!empty($site['worker_mode']))
                <p class="acf-notice">{{ $t('page_worker_mode') }}</p>
            @endif
            <div class="acf-row">
                <label>
                    <input type="checkbox" data-acf-realip @checked(!empty($site['enabled'])) @disabled(!$manage)>
                    {{ $t('page_realip') }}
                </label>
            </div>
            @if (empty($site['enabled']) && !empty($site['peer_is_cloudflare']))
                <p class="acf-notice">{{ $t('page_realip_suggest') }}</p>
            @elseif (!empty($site['upstream']))
                <p class="acf-muted">{{ $t('page_realip_upstream') }}</p>
            @endif
        </div>

        <div class="acf-card acf-wide">
            <h2>{{ $t('page_jobs') }}</h2>
            @if ($d['jobs'] === [])
                <p class="acf-muted">{{ $t('cli_no_purges') }}</p>
            @else
                <table>
                    <thead><tr><th>#</th><th>{{ $t('page_at') }}</th><th>{{ $t('page_hosts') }}</th><th>{{ $t('page_reason') }}</th><th>{{ $t('page_what') }}</th><th>{{ $t('page_status') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($d['jobs'] as $job)
                        <tr>
                            <td>{{ $job['id'] }}</td>
                            <td>{{ $job['created_at'] }}</td>
                            <td>{{ $job['host'] }}</td>
                            <td>{{ $job['reason'] }}</td>
                            <td>
                                @if ($job['everything'])
                                    {{ $t('page_everything') }}
                                @endif
                                @if ($job['url_count'] > 0)
                                    <details><summary>{{ $t('page_url_count', ['count' => $job['url_count']]) }}</summary>
                                        @foreach ($job['urls'] as $url)<div><code>{{ $url }}</code></div>@endforeach
                                    </details>
                                @endif
                                @if (($job['prefix_count'] ?? 0) > 0)
                                    <details><summary>{{ $t('page_prefix_count', ['count' => $job['prefix_count']]) }}</summary>
                                        @foreach ($job['prefixes'] as $prefix)<div><code>{{ $prefix }}*</code></div>@endforeach
                                    </details>
                                @endif
                            </td>
                            <td><span class="acf-badge acf-{{ $job['status'] }}">{{ $job['status'] }}</span>@if ($job['attempts'] > 1) <span class="acf-muted">×{{ $job['attempts'] }}</span>@endif</td>
                            <td>
                                @if ($job['note'])<span class="acf-muted">{{ $job['note'] }}</span>@endif
                                @if ($job['error'])<span class="acf-badge acf-no">{{ $job['error'] }}</span>@endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
</section>

@php $rules = $d['rules']; @endphp
<section class="acf-panel" data-acf-panel="rules" hidden>
    <div class="acf-grid">
        <div class="acf-card acf-wide">
            <p>{{ $t('rules_intro', ['ttl' => $rules['edge_ttl']]) }}</p>
            @if ($rules['marketing'])
                <p class="acf-muted">{{ $t('rules_marketing') }}</p>
            @endif
            @if ($rules['static'])
                <p class="acf-muted">{{ $t('rules_static') }}</p>
            @endif
            @if ($rules['zones'] === [])
                <p class="acf-notice">{{ $t('rules_no_zones') }}</p>
                @include('aCloudflare::setup-steps', ['elsewhere' => true])
            @elseif ($manage)
                <div class="acf-row">
                    <button type="button" class="acf-btn acf-primary" data-acf-post="rules/apply">{{ $t('rules_apply') }}</button>
                    <button type="button" class="acf-btn acf-danger" data-acf-rules-remove>{{ $t('rules_remove') }}</button>
                </div>
            @endif
        </div>

        @if ($rules['zones'] !== [])
            <div class="acf-card acf-wide">
                <h2>{{ $t('rules_check') }}</h2>
                <p class="acf-muted">{{ $t('rules_check_hint') }}</p>
                <form data-acf-check class="acf-row">
                    <input type="text" name="path" placeholder="/catalog/item/" spellcheck="false" style="max-width: 420px">
                    <button type="submit" class="acf-btn">{{ $t('rules_check_run') }}</button>
                </form>
                <div data-acf-check-result></div>
            </div>
        @endif

        @foreach ($rules['zones'] as $zone)
            @php
                $alt = $zone['alternative'];
                $owners = implode(', ', $zone['page_owners']);
                $other = $alt['length'] !== null ? $t('rules_alt_length', ['length' => $alt['length']]) : $t('rules_alt_' . $alt['note'], ['packages' => $owners]);
            @endphp
            <div class="acf-card acf-wide" data-acf-rule-zone="{{ $zone['zone'] }}">
                <h2>{{ $t('rules_zone', ['zone' => $zone['zone']]) }}</h2>
                <p>
                    <span class="acf-badge acf-{{ $zone['active'] ? 'yes' : 'no' }}">{{ $zone['active'] ? $t('rules_state_active') : $t('rules_state_inactive') }}</span>
                    @if ($zone['applied_at'])
                        <span class="acf-badge acf-{{ $zone['current'] ? 'yes' : 'unknown' }}">{{ $zone['current'] ? $t('rules_state_current') : $t('rules_state_outdated') }}</span>
                        <span class="acf-muted">{{ $t('rules_applied_at', ['at' => $zone['applied_at']]) }}</span>
                    @endif
                </p>
                <p class="acf-muted">{{ implode(', ', $zone['hosts']) }}</p>
                @if ($zone['too_long'])
                    <p class="acf-notice acf-error">{{ $t('rules_too_long', ['length' => $zone['length'], 'max' => $zone['max_length']]) }}</p>
                @endif
                <p>{{ $zone['mode'] === 'allow'
                    ? $t('rules_mode_allow', ['count' => $zone['listed'], 'length' => $zone['length'], 'max' => $zone['max_length'], 'other' => $other])
                    : $t('rules_mode_deny', ['length' => $zone['length'], 'max' => $zone['max_length'], 'other' => $other]) }}</p>
                @if ($zone['mode'] === 'allow' && $owners !== '')
                    <p class="acf-notice acf-error">{{ $t('rules_allow_package_pages', ['packages' => $owners]) }}</p>
                @endif

                <div class="acf-grid acf-rule-lists">
                    <div class="acf-rule-list" data-acf-rule-list>
                        <h2><span class="acf-badge acf-yes">{{ $t('rules_cached') }}</span></h2>
                        <p class="acf-muted">{{ $zone['mode'] === 'allow' ? $t('rules_cached_listed', ['count' => $zone['listed']]) : $t('rules_cached_default') }}</p>
                        @if (count($zone['cached']) > 15)
                            <input type="text" data-acf-filter placeholder="{{ $t('rules_filter') }}" spellcheck="false">
                        @endif
                        @include('aCloudflare::rule-rows', ['rows' => $zone['cached'], 'cached' => true])
                        @if ($zone['suggested'] !== [])
                            <h3>{{ $t('rules_suggested_title') }}</h3>
                            <p class="acf-muted">{{ $t('rules_suggested') }}</p>
                            @include('aCloudflare::rule-rows', ['rows' => $zone['suggested'], 'cached' => true])
                        @endif
                        @if ($zone['removed'] !== [])
                            <h3>{{ $t('rules_removed') }}</h3>
                            @include('aCloudflare::rule-rows', ['rows' => $zone['removed'], 'cached' => true])
                        @endif
                    </div>
                    <div class="acf-rule-list" data-acf-rule-list>
                        <h2><span class="acf-badge acf-no">{{ $t('rules_not_cached') }}</span></h2>
                        <p class="acf-muted">{{ $t('rules_not_cached_hint') }}@if ($zone['mode'] === 'allow') {{ $t('rules_not_cached_unlisted') }}@endif</p>
                        @if (count($zone['not_cached']) > 15)
                            <input type="text" data-acf-filter placeholder="{{ $t('rules_filter') }}" spellcheck="false">
                        @endif
                        @include('aCloudflare::rule-rows', ['rows' => $zone['not_cached'], 'cached' => false])
                        @if ($rules['uncached_header'])
                            <h3>{{ $t('rules_uncached_title', ['count' => count($zone['uncached_pages'])]) }}</h3>
                            <p class="acf-muted">{{ $t('rules_uncached') }}</p>
                            @if (!$zone['uncached_rule'])
                                <p class="acf-notice acf-error">{{ $t('rules_uncached_inactive') }}</p>
                            @endif
                            <ul class="acf-rule-rows" data-acf-uncached>
                                @foreach ($zone['uncached_pages'] as $page)
                                    <li><code>{{ $page['path'] }}</code> <span class="acf-muted">{{ $page['title'] }}</span></li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </div>

                <details><summary>{{ $t('rules_expression', ['length' => $zone['length']]) }}</summary>
                    <pre><code data-acf-expression>{{ $zone['expression'] }}</code></pre>
                </details>
                <details><summary>{{ $t('rules_sources') }}</summary>
                    <table>
                        <thead><tr><th>{{ $t('rules_source') }}</th><th>{{ $t('rules_paths') }}</th><th>{{ $t('rules_cookies') }}</th><th>{{ $t('rules_query_params') }}</th></tr></thead>
                        <tbody>
                        @foreach ($zone['sources'] as $source => $entries)
                            <tr>
                                <td><code>{{ $source }}</code></td>
                                <td>@foreach ($entries['paths'] as $v)<div><code>{{ $v }}</code></div>@endforeach</td>
                                <td>@foreach ($entries['cookies'] as $v)<div><code>{{ $v }}</code></div>@endforeach</td>
                                <td>@foreach ($entries['query_params'] as $v)<div><code>{{ $v }}</code></div>@endforeach</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </details>
                <details><summary>{{ $t('rules_sent') }}</summary>
                    <pre><code>{{ json_encode($zone['rules'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</code></pre>
                </details>
            </div>
        @endforeach

        <div class="acf-card acf-wide">
            <h2>{{ $t('rules_user') }}</h2>
            <p class="acf-muted">{{ $t('rules_user_hint') }}</p>
            <form data-acf-form="rules/bypass">
                <div class="acf-grid">
                    @foreach (['paths', 'cookies', 'query_params'] as $kind)
                        <label>{{ $t('rules_' . $kind) }}
                            <textarea name="{{ $kind }}" spellcheck="false" placeholder="{{ $t('rules_' . $kind . '_placeholder') }}" @disabled(!$manage)>{{ implode("\n", $rules['user'][$kind]) }}</textarea>
                        </label>
                    @endforeach
                </div>
                @if ($manage)
                    <div class="acf-row"><button type="submit" class="acf-btn">{{ $t('page_save') }}</button></div>
                @endif
            </form>
        </div>
    </div>
</section>

@php $doctor = $d['doctor']; @endphp
<section class="acf-panel" data-acf-panel="doctor" hidden>
    <div class="acf-grid">
        @if (!$d['setup']['zone'])
            <div class="acf-card acf-wide">
                <p class="acf-notice">{{ $t('rules_no_zones') }}</p>
                @include('aCloudflare::setup-steps', ['elsewhere' => true])
            </div>
        @endif

        <div class="acf-card acf-wide">
            <p>{{ $t('doctor_intro') }}</p>
            @if ($manage)
                <div class="acf-row">
                    <button type="button" class="acf-btn acf-primary" data-acf-post="doctor/run">{{ $t('doctor_run') }}</button>
                    <button type="button" class="acf-btn" data-acf-post="doctor/origin">{{ $t('doctor_origin_run') }}</button>
                    <button type="button" class="acf-btn" data-acf-post="doctor/scan">{{ $t('doctor_scan_run') }}</button>
                </div>
            @endif
        </div>

        @if ($doctor['zones'] === [])
            <div class="acf-card acf-wide"><p class="acf-muted">{{ $t('doctor_never') }}</p></div>
        @endif

        @foreach ($doctor['zones'] as $zone)
            <div class="acf-card acf-wide" data-acf-doctor-zone="{{ $zone['zone'] }}">
                <h2>{{ $t('rules_zone', ['zone' => $zone['zone']]) }}</h2>
                <p class="acf-muted">{{ $t('doctor_checked_at', ['at' => $zone['checked_at'] ?? '-']) }}</p>
                @if ($zone['error'])
                    <p class="acf-notice acf-error">{{ $zone['error'] }}</p>
                @endif
                @if ($zone['read_only'])
                    <div class="acf-notice" data-acf-read-only><p>{{ $t('doctor_read_only') }}</p>@include('aCloudflare::permission-fix', ['row' => 'settings_doctor'])</div>
                @endif
                @if ($zone['items'] !== [])
                    <table>
                        <thead><tr><th>{{ $t('doctor_setting') }}</th><th>{{ $t('doctor_value') }}</th><th></th><th></th></tr></thead>
                        <tbody>
                        @foreach ($zone['items'] as $item)
                            @php $badge = ['ok' => 'yes', 'warn' => 'unknown', 'bad' => 'no', 'unavailable' => ''][$item['status']] ?? ''; @endphp
                            <tr>
                                <td><strong>{{ $item['title'] }}</strong><div class="acf-muted">{{ $item['why'] }}</div></td>
                                <td><code>{{ $item['value_label'] }}</code></td>
                                <td><span class="acf-badge acf-{{ $badge }}">{{ $t('doctor_status_' . $item['status']) }}</span></td>
                                <td>
                                    @if ($item['fixable'])
                                        <button type="button" class="acf-btn" data-acf-post="doctor/fix" data-acf-data="{{ json_encode(['zone' => $zone['zone'], 'key' => $item['key']]) }}">{{ $t('doctor_fix', ['value' => $item['fix_label']]) }}</button>
                                    @endif
                                    @if ($item['options'] !== [])
                                        <form class="acf-row acf-doctor-set" data-acf-form="doctor/fix" data-acf-doctor-set="{{ $item['key'] }}"@if ($item['key'] === 'ssl') data-acf-confirm="{{ $t('doctor_ssl_confirm') }}"@endif>
                                            <input type="hidden" name="zone" value="{{ $zone['zone'] }}">
                                            <input type="hidden" name="key" value="{{ $item['key'] }}">
                                            <select name="value" aria-label="{{ $t('doctor_set_label', ['setting' => $item['title']]) }}">
                                                @if (!array_key_exists((string) $item['value'], $item['options']))
                                                    <option value="{{ (string) $item['value'] }}" selected>{{ $item['value_label'] }}</option>
                                                @endif
                                                @foreach ($item['options'] as $optionValue => $optionLabel)
                                                    <option value="{{ $optionValue }}" {{ (string) $item['value'] === (string) $optionValue ? 'selected' : '' }}>{{ $optionLabel }}</option>
                                                @endforeach
                                            </select>
                                            <button type="submit" class="acf-btn">{{ $t('doctor_set') }}</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        @endforeach

        <div class="acf-card acf-wide" data-acf-origin>
            <h2>{{ $t('doctor_origin') }}</h2>
            <table>
                <tbody>
                @foreach ([...$doctor['origin'], ...($doctor['network']['items'] ?? [])] as $item)
                    @php $badge = ['ok' => 'yes', 'warn' => 'unknown', 'bad' => 'no'][$item['status']] ?? ''; @endphp
                    <tr>
                        <td><span class="acf-badge acf-{{ $badge }}">{{ $t('doctor_status_' . $item['status']) }}</span></td>
                        <td>
                            {{ $item['text'] }}
                            @if ($item['key'] === 'realip' && $item['status'] === 'warn' && $manage)
                                <button type="button" class="acf-btn" data-acf-post="realip" data-acf-data="{{ json_encode(['enabled' => '1']) }}">{{ $t('doctor_realip_enable') }}</button>
                            @endif
                            @if (isset($item['snippet'], $doctor['snippets'][$item['snippet']]))
                                <details class="acf-snippet" data-acf-snippet="{{ $item['snippet'] }}">
                                    <summary>{{ $t('doctor_snippet', ['command' => 'php artisan cloudflare:server --' . $item['snippet']]) }}</summary>
                                    <pre>{{ $doctor['snippets'][$item['snippet']] }}</pre>
                                </details>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @if ($doctor['network'])
                <p class="acf-muted">{{ $t('doctor_checked_at', ['at' => $doctor['network']['checked_at']]) }} ({{ $doctor['network']['url'] }})</p>
            @else
                <p class="acf-muted">{{ $t('doctor_origin_never') }}</p>
            @endif
        </div>

        <div class="acf-card acf-wide" data-acf-templates>
            <h2>{{ $t('doctor_templates') }}</h2>
            <p class="acf-muted">{{ $t('doctor_templates_hint') }}</p>
            @if ($doctor['templates'] === null)
                <p class="acf-muted">{{ $t('doctor_templates_never') }}</p>
            @elseif ($doctor['templates']['templates'] === [] && $doctor['templates']['documents'] === [])
                <p class="acf-notice acf-ok">{{ $t('doctor_templates_clean') }}</p>
            @else
                <p>{{ $t('doctor_templates_total', ['count' => $doctor['templates']['total']]) }}</p>
                @php
                    // One row per template and per snippet found in page content, each with a count and a sample.
                    // A stored scan from before the grouping lists single documents (with an id): same shape here.
                    $scanRows = [];
                    foreach ($doctor['templates']['templates'] as $template) {
                        $scanRows[] = ['template' => $template['id'], 'label' => $template['name'], 'count' => $template['documents'], 'sample' => $template['sample'], 'reasons' => $template['reasons']];
                    }
                    foreach ($doctor['templates']['documents'] as $doc) {
                        $scanRows[] = isset($doc['id'])
                            ? ['template' => null, 'label' => $t('doctor_document', ['id' => $doc['id']]), 'count' => 1, 'sample' => [$doc], 'reasons' => $doc['reasons'] ?? []]
                            : ['template' => null, 'label' => $t('doctor_page_content'), 'count' => (int) ($doc['documents'] ?? 0), 'sample' => $doc['sample'] ?? [], 'reasons' => $doc['reasons'] ?? []];
                    }
                @endphp
                <table data-acf-template-scan>
                    <thead><tr><th>{{ $t('doctor_template') }}</th><th>{{ $t('doctor_snippet_name') }}</th><th>{{ $t('doctor_reasons') }}</th><th>{{ $t('doctor_found_in') }}</th><th>{{ $t('doctor_documents') }}</th></tr></thead>
                    <tbody>
                    @foreach ($scanRows as $row)
                        @php
                            $groups = \Elcreator\aCloudflare\Doctor\TemplateScan::groups($row['reasons']);
                        @endphp
                        @foreach ($groups as $i => $group)
                            <tr>
                                @if ($i === 0)
                                    <td rowspan="{{ count($groups) }}">@if ($row['template'] !== null)<a href="{{ $doctor['manager'] }}?a=16&amp;id={{ $row['template'] }}" target="_blank" rel="noopener">#{{ $row['template'] }}</a> @endif{{ $row['label'] }}</td>
                                @endif
                                <td>@if ($group['name'] !== '')<code>{{ $group['name'] }}</code>@else<span class="acf-muted">-</span>@endif</td>
                                <td>@foreach ($group['reasons'] as $reason)<div>{{ $t('doctor_reason_' . $reason) }}</div>@endforeach</td>
                                <td>@foreach ($group['where'] as $where)<div><code>{{ $where }}</code></div>@endforeach</td>
                                @if ($i === 0)
                                    <td rowspan="{{ count($groups) }}">
                                        {{ $row['count'] }}
                                        @foreach ($row['sample'] as $doc)<div class="acf-muted">@if (isset($doc['id']))<a href="{{ $doctor['manager'] }}?a=27&amp;id={{ (int) $doc['id'] }}" target="_blank" rel="noopener">{{ (int) $doc['id'] }}</a>@endif <code>{{ $doc['url'] ?? '' }}</code> {{ $doc['title'] ?? '' }}</div>@endforeach
                                        @if ($row['count'] > count($row['sample']))<div class="acf-muted">{{ $t('doctor_more', ['count' => $row['count'] - count($row['sample'])]) }}</div>@endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
                @if (\Elcreator\aCloudflare\Doctor\TemplateScan::found($doctor['templates'], 'csrf'))
                    <p class="acf-notice" data-acf-csrf-advice>{{ $t('doctor_advice_csrf') }}</p>
                @endif
            @endif
        </div>
    </div>
</section>

@php
    $ts = $d['turnstile'];
@endphp
<section class="acf-panel" data-acf-panel="security" hidden>
    <div class="acf-grid">
        @if (!$d['setup']['zone'])
            <div class="acf-card acf-wide">
                <p class="acf-notice">{{ $t('rules_no_zones') }}</p>
                @include('aCloudflare::setup-steps', ['elsewhere' => true])
            </div>
        @endif

        <div class="acf-card" data-acf-turnstile>
            <h2>{{ $t('turnstile_title') }}</h2>
            <p>{{ $t('turnstile_intro') }}</p>
            <p>
                <span class="acf-badge {{ $ts['enabled'] ? 'acf-yes' : 'acf-no' }}">{{ $ts['enabled'] ? $t('turnstile_on') : $t('turnstile_off') }}</span>
                @if ($ts['source'] === 'test')
                    <span class="acf-muted">{{ $t('turnstile_source_test') }}</span>
                @elseif ($ts['source'] === 'env')
                    <span class="acf-muted">{{ $t('page_source_env') }}</span>
                @elseif ($ts['source'] === 'file')
                    <span class="acf-muted">{{ $t('page_source_file') }}</span>
                @endif
            </p>
            @if ($ts['switched_off'])
                <p class="acf-muted">{{ $t('turnstile_switched_off') }}</p>
            @elseif ($ts['source'] === null)
                <p class="acf-muted">{{ $t('turnstile_no_keys') }}</p>
            @else
                <p>{{ $t('turnstile_site_key') }}: <code>{{ $ts['site_key'] }}</code></p>
            @endif
            @if ($ts['captcha'])
                <p class="acf-notice">{{ $t('origin_turnstile_captcha') }}</p>
            @endif
            <p class="acf-muted">{{ $t('turnstile_forms_hint') }}</p>
        </div>

        @if ($manage)
            <div class="acf-card">
                <h2>{{ $t('turnstile_keys_save') }}</h2>
                @if ($ts['shadowed'])
                    <p class="acf-notice">{{ $t('turnstile_keys_shadowed') }}</p>
                @endif
                <form data-acf-form="turnstile/keys" autocomplete="off">
                    <input type="text" name="site_key" autocomplete="off" aria-label="{{ $t('turnstile_site_key') }}" placeholder="{{ $t('turnstile_site_key') }}">
                    <input type="password" name="secret_key" autocomplete="new-password" aria-label="{{ $t('turnstile_secret_key') }}" placeholder="{{ $t('turnstile_secret_key') }}">
                    <div class="acf-row">
                        <button type="submit" class="acf-btn acf-primary">{{ $t('page_save') }}</button>
                        <span class="acf-muted">{{ $t('page_token_file', ['file' => $ts['file']]) }}</span>
                    </div>
                </form>
            </div>
        @endif

        @php
            $sec = $d['security'];
            $waf = $sec['waf'];
            $panicZones = $sec['panic']['zones'];
            $levelsByZone = [];
            foreach ($sec['toggles'] as $tz) { $levelsByZone[$tz['zone']] = $tz['security_level']; }
        @endphp
        <div class="acf-card acf-wide" data-acf-panic>
            <h2>{{ $t('panic_title') }}</h2>
            <p>{{ $t('panic_intro') }}</p>
            @foreach ($panicZones as $p)
                <p class="acf-notice acf-error" data-acf-panic-zone="{{ $p['zone'] }}">
                    {{ $t('panic_active', ['zone' => $p['zone'], 'level' => $t('panic_level_' . $p['level']), 'until' => $p['until'], 'previous' => $p['previous']]) }}
                    @if ($p['error'])<br>{{ $p['error'] }}@endif
                </p>
            @endforeach
            @if ($levelsByZone !== [])
                <p class="acf-muted">@foreach ($levelsByZone as $zid => $lvl){{ $t('panic_current', ['zone' => $zid, 'level' => $lvl ?? '-']) }} @endforeach</p>
            @endif
            @if ($manage && $d['zones']['entries'] !== [])
                <form data-acf-form="security/panic" data-acf-confirm="{{ $t('panic_confirm') }}">
                    <div class="acf-row">
                        <select name="level" aria-label="{{ $t('panic_level') }}">
                            @foreach ($sec['panic']['levels'] as $lvl)
                                <option value="{{ $lvl }}">{{ $t('panic_level_' . $lvl) }}</option>
                            @endforeach
                        </select>
                        <label>{{ $t('panic_hours') }} <input type="number" name="hours" min="1" max="{{ $sec['panic']['max_hours'] }}" value="{{ $sec['panic']['hours'] }}" style="width:5em"></label>
                        <button type="submit" class="acf-btn acf-danger">{{ $t('panic_engage') }}</button>
                        @if ($panicZones !== [])
                            <button type="button" class="acf-btn" data-acf-post="security/calm">{{ $t('panic_release') }}</button>
                        @endif
                    </div>
                </form>
            @endif
        </div>

        <div class="acf-card acf-wide" data-acf-suggestions>
            <h2>{{ $t('security_suggestions') }}</h2>
            <p class="acf-muted">{{ $t('security_auto_' . $sec['auto_respond']) }}</p>
            @if ($sec['suggestions'] === [])
                <p class="acf-muted">{{ $t('security_suggestions_none') }}</p>
            @else
                <table>
                    <thead><tr><th>{{ $t('security_ip') }}</th><th>{{ $t('security_mode') }}</th><th>{{ $t('security_reason') }}</th><th>{{ $t('security_seen') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($sec['suggestions'] as $s)
                        <tr data-acf-suggestion="{{ $s['ip'] }}">
                            <td><code>{{ $s['ip'] }}</code></td>
                            <td>{{ $t('security_mode_' . ($s['mode'] === 'block' ? 'block' : 'challenge')) }}</td>
                            <td>{{ $s['note'] }} @if (is_array($s['kinds']) && $s['kinds'] !== [])<span class="acf-muted">({{ implode(', ', array_map('strval', $s['kinds'])) }})</span>@endif</td>
                            <td>{{ $s['at'] }} <span class="acf-muted">&times;{{ $s['count'] }}</span></td>
                            <td>
                                @if ($manage)
                                    <button type="button" class="acf-btn acf-primary" data-acf-post="security/suggestion/accept" data-acf-data="{{ json_encode(['ip' => $s['ip']]) }}">{{ $t('security_accept') }}</button>
                                    <button type="button" class="acf-btn" data-acf-post="security/suggestion/dismiss" data-acf-data="{{ json_encode(['ip' => $s['ip']]) }}">{{ $t('page_dismiss') }}</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </div>

        <div class="acf-card acf-wide" data-acf-ip-actions>
            <h2>{{ $t('security_ip_actions') }}</h2>
            @if ($sec['ip_actions'] === [])
                <p class="acf-muted">{{ $t('security_ip_actions_none') }}</p>
            @else
                <table>
                    <thead><tr><th>{{ $t('security_ip') }}</th><th>{{ $t('security_mode') }}</th><th>{{ $t('security_source') }}</th><th>{{ $t('security_expires') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($sec['ip_actions'] as $a)
                        <tr data-acf-ip-action="{{ $a['ip'] }}">
                            <td><code>{{ $a['ip'] }}</code>@if ($a['note'] !== '')<div class="acf-muted">{{ $a['note'] }}</div>@endif</td>
                            <td>{{ $t('security_mode_' . ($a['mode'] === 'block' ? 'block' : 'challenge')) }}</td>
                            <td>{{ $a['source'] }} <span class="acf-muted">{{ $a['created_at'] }}</span></td>
                            <td>{{ $a['expires_at'] ?? $t('security_permanent') }}</td>
                            <td>
                                @if ($manage)
                                    <button type="button" class="acf-btn" data-acf-post="security/ip/lift" data-acf-data="{{ json_encode(['ip' => $a['ip']]) }}">{{ $t('security_lift') }}</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
            @if ($manage)
                <form data-acf-form="security/ip/place" autocomplete="off">
                    <div class="acf-row">
                        <input type="text" name="ip" placeholder="{{ $t('security_ip') }}" aria-label="{{ $t('security_ip') }}" style="max-width:16em">
                        <select name="mode" aria-label="{{ $t('security_mode') }}">
                            <option value="challenge">{{ $t('security_mode_challenge') }}</option>
                            <option value="block">{{ $t('security_mode_block') }}</option>
                        </select>
                        <select name="ttl" aria-label="{{ $t('security_expires') }}">
                            <option value="3600">{{ $t('security_ttl_hour') }}</option>
                            <option value="86400" selected>{{ $t('security_ttl_day') }}</option>
                            <option value="604800">{{ $t('security_ttl_week') }}</option>
                            <option value="">{{ $t('security_permanent') }}</option>
                        </select>
                        <input type="text" name="note" placeholder="{{ $t('security_note') }}" aria-label="{{ $t('security_note') }}" style="max-width:20em">
                        <button type="submit" class="acf-btn acf-primary">{{ $t('security_place') }}</button>
                    </div>
                </form>
            @endif
        </div>

        <div class="acf-card acf-wide" data-acf-waf>
            <h2>{{ $t('waf_title') }}</h2>
            <p>{{ $t('waf_intro') }}</p>
            @if ($waf['covers_visitor'] === false)
                <p class="acf-notice acf-error" data-acf-lockout>{{ $t('waf_allowlist_self') }}</p>
            @endif
            <form data-acf-form="security/waf">
                <label><input type="checkbox" name="allowlist" value="1" @checked($waf['settings']['allowlist']['enabled']) @disabled(!$manage)> {{ $t('waf_allowlist') }}</label>
                <div class="acf-muted">{{ $t('waf_allowlist_hint') }}</div>
                <div class="acf-grid">
                    <label>{{ $t('waf_ips') }}<textarea name="ips" spellcheck="false" placeholder="{{ $t('waf_ips_placeholder') }}" @disabled(!$manage)>{{ implode("\n", $waf['settings']['allowlist']['ips']) }}</textarea></label>
                    <label>{{ $t('waf_countries') }}<textarea name="countries" spellcheck="false" placeholder="{{ $t('waf_countries_placeholder') }}" @disabled(!$manage)>{{ implode("\n", $waf['settings']['allowlist']['countries']) }}</textarea></label>
                </div>
                <label><input type="checkbox" name="probes" value="1" @checked($waf['settings']['probes']['enabled']) @disabled(!$manage)> {{ $t('waf_probes', ['paths' => implode(', ', $waf['probes'])]) }}</label><br>
                <label><input type="checkbox" name="login_rate" value="1" @checked($waf['settings']['login_rate']['enabled']) @disabled(!$manage)> {{ $t('waf_login_rate', $waf['login_rate']) }}</label>
                <div class="acf-muted">{{ $t('waf_login_rate_hint') }}</div>
                @if ($manage)
                    <div class="acf-row"><button type="submit" class="acf-btn">{{ $t('page_save') }}</button></div>
                @endif
            </form>
            @if ($manage && $waf['zones'] !== [])
                <div class="acf-row">
                    <button type="button" class="acf-btn acf-primary" data-acf-post="security/waf/apply">{{ $t('waf_apply') }}</button>
                    <button type="button" class="acf-btn acf-danger" data-acf-post="security/waf/remove" data-acf-data="{{ json_encode(['confirm' => '1']) }}" data-acf-confirm="{{ $t('waf_remove_confirm') }}">{{ $t('waf_remove') }}</button>
                </div>
            @endif
            @foreach ($waf['zones'] as $wz)
                <div data-acf-waf-zone="{{ $wz['zone'] }}">
                    <h2>{{ $t('rules_zone', ['zone' => $wz['zone']]) }}</h2>
                    <p>
                        @if ($wz['applied_at'])
                            <span class="acf-badge acf-{{ $wz['current'] ? 'yes' : 'unknown' }}">{{ $wz['current'] ? $t('rules_state_current') : $t('rules_state_outdated') }}</span>
                            <span class="acf-muted">{{ $t('rules_applied_at', ['at' => $wz['applied_at']]) }}</span>
                        @else
                            <span class="acf-badge">{{ $t('waf_never') }}</span>
                        @endif
                    </p>
                    @if ($wz['error'])
                        <p class="acf-notice acf-error">{{ $wz['error'] }}</p>
                    @endif
                    @if ($wz['foreign_ratelimit'] > 0)
                        <p class="acf-notice">{{ $t('waf_foreign_ratelimit', ['count' => $wz['foreign_ratelimit']]) }}</p>
                    @endif
                    @if ($wz['skip_paths'] !== [])
                        <p class="acf-muted">{{ $t('waf_skip_paths') }} @foreach ($wz['skip_paths'] as $sp)<code>{{ $sp }}</code> @endforeach</p>
                    @endif
                    <details><summary>{{ $t('rules_sent') }}</summary>
                        <pre><code>{{ json_encode($wz['phases'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</code></pre>
                    </details>
                </div>
            @endforeach
        </div>

        <div class="acf-card acf-wide" data-acf-toggles>
            <h2>{{ $t('toggles_title') }}</h2>
            @if ($manage && $d['zones']['entries'] !== [])
                <div class="acf-row"><button type="button" class="acf-btn" data-acf-post="security/toggles/read">{{ $t('toggles_read') }}</button></div>
            @endif
            @if ($sec['toggles'] === [])
                <p class="acf-muted">{{ $t('toggles_never') }}</p>
            @endif
            @foreach ($sec['toggles'] as $tz)
                <h2>{{ $t('rules_zone', ['zone' => $tz['zone']]) }}</h2>
                <p class="acf-muted">{{ $t('doctor_checked_at', ['at' => $tz['checked_at'] ?? '-']) }}</p>
                @if ($tz['error'])
                    <p class="acf-notice acf-error">{{ $tz['error'] }}</p>
                @endif
                <table>
                    <tbody>
                    @foreach ($tz['items'] as $item)
                        <tr data-acf-toggle="{{ $item['key'] }}">
                            <td><strong>{{ $item['title'] }}</strong><div class="acf-muted">{{ $item['why'] }}</div><div class="acf-notice">{{ $item['warn'] }}</div></td>
                            <td><span class="acf-badge acf-{{ $state($item['on']) }}">{{ $item['on'] === true ? $t('toggle_on') : ($item['on'] === false ? $t('toggle_off') : $t('toggle_unknown')) }}</span></td>
                            <td>
                                @if ($item['read_only'])
                                    <span class="acf-muted">{{ $t('toggle_read_only') }}</span>
                                    @include('aCloudflare::permission-fix', ['row' => \Elcreator\aCloudflare\Security\Toggles::TOGGLES[$item['key']]['path'] === 'bot_management' ? 'bots' : 'settings_doctor'])
                                @elseif ($manage && $item['on'] !== null)
                                    <button type="button" class="acf-btn" data-acf-post="security/toggle" data-acf-data="{{ json_encode(['zone' => $tz['zone'], 'key' => $item['key'], 'enabled' => $item['on'] ? '0' : '1']) }}" @if (!$item['on']) data-acf-confirm="{{ $item['warn'] }}" @endif>{{ $item['on'] ? $t('toggle_turn_off') : $t('toggle_turn_on') }}</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endforeach
        </div>
    </div>
</section>

@php
    $an = $d['analytics'];
    $pct = static fn ($ratio) => \Elcreator\aCloudflare\Analytics\Format::percent($ratio);
    $num = static fn ($value) => \Elcreator\aCloudflare\Analytics\Format::count($value);
    $bytes = static fn ($value) => \Elcreator\aCloudflare\Analytics\Format::bytes($value);
@endphp
<section class="acf-panel" data-acf-panel="analytics" hidden>
    <div class="acf-grid">
        @if (!$d['setup']['zone'])
            <div class="acf-card acf-wide">
                <p class="acf-notice">{{ $t('rules_no_zones') }}</p>
                @include('aCloudflare::setup-steps', ['elsewhere' => true])
            </div>
        @endif

        <div class="acf-card acf-wide">
            <p>{{ $t('analytics_intro') }}</p>
            @foreach ($an['zones'] as $zone)
                <p class="acf-muted" data-acf-analytics-zone="{{ $zone['zone'] }}">
                    {{ $t('rules_zone', ['zone' => $zone['zone']]) }}:
                    {{ $zone['fetched_at'] ? $t('analytics_updated', ['at' => $zone['fetched_at']]) : $t('analytics_never') }}
                </p>
                @if ($zone['denied'])
                    <div class="acf-notice acf-error" data-acf-analytics-denied><p>{{ $t('analytics_denied') }}</p>@include('aCloudflare::permission-fix', ['row' => 'analytics'])</div>
                @elseif ($zone['error'])
                    <p class="acf-notice acf-error">{{ $zone['error'] }}</p>
                @endif
            @endforeach
            @if ($manage && $an['zones'] !== [])
                <div class="acf-row">
                    <button type="button" class="acf-btn acf-primary" data-acf-post="analytics/refresh">{{ $t('analytics_refresh') }}</button>
                </div>
            @endif
        </div>

        @if ($an['has_data'])
            <div class="acf-card acf-wide" data-acf-analytics-totals>
                <h2>{{ $t('analytics_totals') }}</h2>
                <table>
                    <thead><tr><th></th><th>{{ $t('analytics_requests') }}</th><th>{{ $t('analytics_cached_share') }}</th><th>{{ $t('analytics_uncached') }}</th><th>{{ $t('analytics_bandwidth_saved') }}</th><th>{{ $t('analytics_threats') }}</th><th>{{ $t('analytics_page_views') }}</th></tr></thead>
                    <tbody>
                    @foreach ($an['periods'] as $period => $sum)
                        <tr>
                            <th>{{ $t('analytics_period_' . $period) }}</th>
                            <td>{{ $num($sum['requests']) }}</td>
                            <td>{{ $pct($sum['cache_ratio']) }}</td>
                            <td>{{ $num($sum['uncached_requests']) }}</td>
                            <td>{{ $bytes($sum['cached_bytes']) }} ({{ $pct($sum['bandwidth_ratio']) }})</td>
                            <td>{{ $num($sum['threats']) }}</td>
                            <td>{{ $num($sum['page_views']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>

            <div class="acf-card acf-wide" data-acf-analytics-groups>
                <h2>{{ $t('analytics_groups') }}</h2>
                <p class="acf-muted">{{ $t('analytics_groups_hint') }}</p>
                @if ($an['groups'] === null)
                    <p class="acf-muted">{{ $t('analytics_groups_none') }}</p>
                @else
                    @if ($an['groups']['error'])
                        <p class="acf-notice acf-error">{{ $t('analytics_groups_failed', ['error' => $an['groups']['error']]) }}</p>
                    @endif
                    <table>
                        <thead><tr><th>{{ $t('analytics_group') }}</th><th>{{ $t('analytics_requests') }}</th><th>{{ $t('analytics_cached_share') }}</th></tr></thead>
                        <tbody>
                        @foreach ($an['groups']['items'] as $name => $group)
                            <tr data-acf-group="{{ $name }}">
                                <td>{{ $t('analytics_group_' . $name) }}</td>
                                <td>{{ $num($group['requests']) }}</td>
                                <td>{{ $pct($group['ratio']) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
            </div>

            @if ($an['comparison'] !== null)
                <div class="acf-card acf-wide" data-acf-analytics-humans>
                    <h2>{{ $t('analytics_humans') }}</h2>
                    <p class="acf-muted">{{ $t('analytics_humans_hint') }}</p>
                    <table>
                        <thead><tr><th></th><th>{{ $t('analytics_human_pageviews') }}</th><th>{{ $t('analytics_page_views') }}</th><th>{{ $t('analytics_requests') }}</th><th>{{ $t('analytics_bot_share') }}</th></tr></thead>
                        <tbody>
                        @foreach ($an['comparison'] as $period => $row)
                            <tr>
                                <th>{{ $t('analytics_period_' . $period) }}</th>
                                <td>{{ $row['human'] === null ? '-' : $num($row['human']) }}</td>
                                <td>{{ $num($row['page_views']) }}</td>
                                <td>{{ $num($row['requests']) }}</td>
                                <td>{{ $pct($row['bot_share']) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <div class="acf-card acf-wide" data-acf-analytics-daily>
                <h2>{{ $t('analytics_daily') }}</h2>
                <table>
                    <thead><tr><th>{{ $t('analytics_date') }}</th><th style="width: 50%">{{ $t('analytics_requests') }}</th><th>{{ $t('analytics_cached_share') }}</th><th>{{ $t('analytics_purges') }}</th></tr></thead>
                    <tbody>
                    @foreach ($an['daily'] as $day)
                        <tr>
                            <td><code>{{ $day['date'] }}</code></td>
                            <td>
                                <div style="background: var(--acf-track); height: 10px; width: {{ (float) $day['width'] }}%"><div style="background: #f38020; height: 10px; width: {{ $day['cache_ratio'] === null ? 0 : (float) $day['cache_ratio'] * 100 }}%"></div></div>
                                <span class="acf-muted">{{ $num($day['requests']) }}</span>
                            </td>
                            <td>{{ $pct($day['cache_ratio']) }}</td>
                            <td>
                                @if ($day['purges'])
                                    <span class="acf-badge acf-unknown" data-acf-purge-annotation>{{ $t($day['purges']['everything'] ? 'analytics_purges_everything' : 'analytics_purges_count', ['count' => $day['purges']['count']]) }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="acf-card acf-wide" data-acf-rum>
            <h2>{{ $t('analytics_rum') }}</h2>
            <p class="acf-muted">{{ $t('analytics_rum_hint') }}</p>
            @if ($an['rum']['vitals'])
                <p class="acf-notice" data-acf-one-beacon>{{ $t('analytics_rum_one_beacon') }}</p>
            @endif
            <table>
                <tbody>
                @foreach ($an['zones'] as $zone)
                    @php $rum = $an['rum']['zones'][$zone['zone']] ?? []; $on = ($rum['enabled'] ?? null) === true; $rumState = ['analytics_rum_unknown', 'analytics_rum_on', 'analytics_rum_off'][is_bool($rum['enabled'] ?? null) ? ($on ? 1 : 2) : 0]; @endphp
                    <tr>
                        <td>{{ $t('rules_zone', ['zone' => $zone['zone']]) }}</td>
                        <td>{{ $t($rumState) }}</td>
                        <td>
                            @if (($rum['read_only'] ?? false) === true)
                                <span class="acf-muted">{{ $t('analytics_rum_read_only') }}</span>
                                @include('aCloudflare::permission-fix', ['row' => 'rum'])
                            @elseif (!empty($rum['error']))
                                <span class="acf-muted">{{ $rum['error'] }}</span>
                            @endif
                        </td>
                        <td>
                            @if ($manage)
                                <button type="button" class="acf-btn" data-acf-post="analytics/rum" data-acf-data="{{ json_encode(['zone' => $zone['zone'], 'enabled' => $on ? '0' : '1']) }}">{{ $t($on ? 'analytics_rum_disable' : 'analytics_rum_enable') }}</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
</section>

@php $rd = $d['redirects']; @endphp
<section class="acf-panel" data-acf-panel="redirects" hidden>
    <div class="acf-grid">
        <div class="acf-card acf-wide">
            <p>{{ $t('redirects_intro') }}</p>
            <p class="acf-muted">
                {{ $t($rd['sseo'] ? 'redirects_sseo_on' : 'redirects_sseo_off') }}
                {{ $t($rd['weblinks'] ? 'redirects_weblinks_on' : 'redirects_weblinks_off') }}
                {{ $t($rd['log_moves'] ? 'redirects_moves_on' : 'redirects_moves_off') }}
            </p>
            @if ($rd['zones'] === [])
                <p class="acf-notice">{{ $t('rules_no_zones') }}</p>
                @include('aCloudflare::setup-steps', ['elsewhere' => true])
            @elseif ($manage)
                <div class="acf-row">
                    <button type="button" class="acf-btn acf-primary" data-acf-post="redirects/apply">{{ $t('redirects_apply') }}</button>
                    <button type="button" class="acf-btn acf-danger" data-acf-post="redirects/remove" data-acf-data="{{ json_encode(['confirm' => '1']) }}" data-acf-confirm="{{ $t('redirects_remove_confirm') }}">{{ $t('redirects_remove') }}</button>
                </div>
            @endif
        </div>

        @foreach ($rd['zones'] as $rz)
            <div class="acf-card acf-wide" data-acf-redirect-zone="{{ $rz['zone'] }}">
                <h2>{{ $t('rules_zone', ['zone' => $rz['zone']]) }}</h2>
                <p>
                    @if ($rz['applied_at'])
                        <span class="acf-badge acf-{{ $rz['current'] ? 'yes' : 'unknown' }}">{{ $rz['current'] ? $t('rules_state_current') : $t('rules_state_outdated') }}</span>
                        <span class="acf-muted">{{ $t('redirects_live', ['live' => $rz['live']]) }} · {{ $t('rules_applied_at', ['at' => $rz['applied_at']]) }}</span>
                    @else
                        <span class="acf-badge">{{ $t('waf_never') }}</span>
                    @endif
                    @if ($rz['limit'] !== null)
                        <span class="acf-muted">{{ $t('redirects_limit_known', ['limit' => $rz['limit'], 'foreign' => $rz['foreign']]) }}</span>
                    @endif
                </p>
                @if ($rz['error'])
                    <p class="acf-notice acf-error" data-acf-redirect-error>{{ $rz['error'] }}</p>
                @endif
                @if ($rz['items'] === [] && $rz['over'] === [])
                    <p class="acf-muted">{{ $t('redirects_none') }}</p>
                @else
                    <table>
                        <thead><tr><th>{{ $t('redirects_old') }}</th><th>{{ $t('redirects_target') }}</th><th>{{ $t('redirects_status') }}</th><th>{{ $t('redirects_source') }}</th><th></th></tr></thead>
                        <tbody>
                        @foreach ($rz['items'] as $item)
                            <tr>
                                <td><code>{{ $item['path'] }}</code></td>
                                <td><code>{{ $item['target'] }}</code></td>
                                <td>{{ $item['status'] }}</td>
                                <td>{{ $t('redirects_source_' . $item['source']) }}</td>
                                <td></td>
                            </tr>
                        @endforeach
                        @foreach ($rz['over'] as $item)
                            <tr data-acf-redirect-over>
                                <td><code>{{ $item['path'] }}</code></td>
                                <td><code>{{ $item['target'] }}</code></td>
                                <td>{{ $item['status'] }}</td>
                                <td>{{ $t('redirects_source_' . $item['source']) }}</td>
                                <td><span class="acf-badge acf-no">{{ $t('redirects_over_limit') }}</span></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
                <details><summary>{{ $t('rules_sent') }}</summary>
                    <pre><code>{{ json_encode($rz['rules'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</code></pre>
                </details>
            </div>
        @endforeach

        @if ($rd['skipped'] !== [])
            <div class="acf-card acf-wide">
                <h2>{{ $t('redirects_skipped') }}</h2>
                <table>
                    <thead><tr><th>{{ $t('redirects_source') }}</th><th>{{ $t('redirects_value') }}</th><th>{{ $t('redirects_reason') }}</th></tr></thead>
                    <tbody>
                    @foreach (array_slice($rd['skipped'], 0, 100) as $sk)
                        <tr>
                            <td>{{ $t('redirects_source_' . $sk['source']) }}</td>
                            <td><code>{{ $sk['value'] }}</code></td>
                            <td>{{ $t('redirects_reason_' . $sk['reason']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="acf-card acf-wide">
            <h2>{{ $t('redirects_list') }}</h2>
            <p class="acf-muted">{{ $t('redirects_list_hint') }}</p>
            @if ($rd['list'] !== [])
                <table>
                    <thead><tr><th>{{ $t('redirects_old') }}</th><th>{{ $t('redirects_target') }}</th><th>{{ $t('redirects_status') }}</th><th>{{ $t('redirects_source') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($rd['list'] as $row)
                        <tr data-acf-redirect-row="{{ $row['id'] }}">
                            <td>@if ($row['host'] !== '')<span class="acf-muted">{{ $row['host'] }}</span>@endif<code>{{ $row['old_path'] }}</code></td>
                            <td><code>{{ $row['target'] }}</code></td>
                            <td>{{ $row['status'] }}</td>
                            <td>{{ $t('redirects_source_' . $row['source']) }}</td>
                            <td>
                                @if ($manage)
                                    <button type="button" class="acf-btn" data-acf-post="redirects/delete" data-acf-data="{{ json_encode(['id' => $row['id']]) }}">{{ $t('redirects_delete') }}</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
            @if ($manage)
                <form data-acf-form="redirects/save" autocomplete="off">
                    <div class="acf-row">
                        <input type="text" name="old" placeholder="{{ $t('redirects_old') }}" aria-label="{{ $t('redirects_old') }}" style="max-width:18em">
                        <input type="text" name="target" placeholder="{{ $t('redirects_target') }}" aria-label="{{ $t('redirects_target') }}" style="max-width:24em">
                        <select name="status" aria-label="{{ $t('redirects_status') }}">
                            @foreach ([301, 302, 307, 308] as $code)
                                <option value="{{ $code }}">{{ $code }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="acf-btn acf-primary">{{ $t('redirects_add') }}</button>
                    </div>
                </form>
            @endif
        </div>

        <div class="acf-card acf-wide" data-acf-redirect-suggestions>
            <h2>{{ $t('redirects_suggestions') }}</h2>
            @if (!$rd['suggestions']['available'])
                <p class="acf-muted">{{ $t('redirects_suggestions_off') }}</p>
            @elseif ($rd['suggestions']['items'] === [])
                <p class="acf-muted">{{ $t('redirects_suggestions_none', ['days' => $rd['days']]) }}</p>
            @else
                <p class="acf-muted">{{ $t($rd['sseo'] ? 'redirects_suggestions_to_sseo' : 'redirects_suggestions_to_list', ['days' => $rd['days']]) }}</p>
                <table>
                    <thead><tr><th>{{ $t('redirects_old') }}</th><th>{{ $t('redirects_hits') }}</th><th>{{ $t('redirects_referrers') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($rd['suggestions']['items'] as $sg)
                        <tr>
                            <td><code>{{ $sg['path'] }}</code></td>
                            <td>{{ $sg['hits'] }}</td>
                            <td>@foreach ($sg['referrers'] as $ref)<div class="acf-muted">{{ $ref }}</div>@endforeach</td>
                            <td>
                                @if ($manage)
                                    <form data-acf-form="redirects/suggestion/accept" autocomplete="off">
                                        <div class="acf-row">
                                            <input type="hidden" name="path" value="{{ $sg['path'] }}">
                                            <input type="text" name="target" placeholder="{{ $t('redirects_target') }}" aria-label="{{ $t('redirects_target') }}" style="max-width:18em">
                                            <input type="hidden" name="status" value="301">
                                            <button type="submit" class="acf-btn acf-primary">{{ $t('security_accept') }}</button>
                                            <button type="button" class="acf-btn" data-acf-post="redirects/suggestion/dismiss" data-acf-data="{{ json_encode(['path' => $sg['path']]) }}">{{ $t('page_dismiss') }}</button>
                                        </div>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
</section>

<script type="application/json" id="acf-i18n">{!! json_encode([
    'confirm_everything' => $t('page_confirm_everything'),
    'confirm_rules_remove' => $t('rules_confirm_remove'),
    'queued' => $t('rules_user_queued'),
    'rules_failed' => $t('rules_failed'),
    'done' => $t('page_done'),
    'failed' => $t('page_failed'),
    'network' => $t('page_network_error'),
    'fix_read_only' => $t('doctor_fix_read_only'),
    'edit_token' => $t('perm_edit_token'),
    'check_now' => $t('page_check_now'),
    'copy_group' => $t('perm_copy_group'),
    'copied' => $t('perm_copied'),
    'scope_account' => $t('perm_scope_account'),
    'scope_user' => $t('perm_scope_user'),
    'create_token' => $t('perm_create_token'),
    'edit_how' => $t('perm_edit_how'),
    'rechecking' => $t('perm_rechecking'),
    'rechecked' => $t('perm_rechecked'),
    'fix_failed' => $t('doctor_fix_failed'),
    'cached' => $t('rules_cached'),
    'not_cached' => $t('rules_not_cached'),
    'check_visitors' => $t('rules_check_visitors'),
    'reason_kept' => $t('rules_check_reason_kept'),
    'reason_excluded' => $t('rules_check_reason_excluded'),
    'reason_listed' => $t('rules_check_reason_listed'),
    'reason_not_listed' => $t('rules_check_reason_not_listed'),
    'reason_default' => $t('rules_check_reason_default'),
], $json) !!}</script>
<script>
(function () {
    var body = document.body;
    var base = body.getAttribute('data-base-url');
    var csrf = body.getAttribute('data-csrf');
    var i18n = JSON.parse(document.getElementById('acf-i18n').textContent);
    var box = document.getElementById('acf-message');
    var FLASH = 'acf-flash';

    var AWAY = 'acf-cloudflare-away';

    function link(href, text, primary) {
        var a = document.createElement('a');
        a.className = 'acf-btn' + (primary ? ' acf-primary' : '');
        a.href = href;
        a.target = '_blank';
        a.rel = 'noopener noreferrer';
        a.textContent = text;
        a.addEventListener('click', away);
        return a;
    }

    // `permission`: the token row Cloudflare refused, with links to add it (the server builds the URLs).
    function show(text, kind, permission) {
        box.textContent = '';
        if (text) { box.appendChild(document.createTextNode(text)); }
        if (permission && permission.edit) {
            var p = document.createElement('p');
            p.textContent = permission.message;
            var row = document.createElement('div');
            row.className = 'acf-row';
            row.appendChild(link(permission.edit, i18n.edit_token, true));
            row.appendChild(link(permission.create, i18n.create_token, false));
            if (body.hasAttribute('data-acf-manage')) {
                var again = document.createElement('button');
                again.type = 'button';
                again.className = 'acf-btn';
                again.textContent = i18n.check_now;
                again.addEventListener('click', function () { post('token/check', {}); });
                row.appendChild(again);
            }
            var how = document.createElement('p');
            how.className = 'acf-muted';
            how.textContent = i18n.edit_how;
            box.appendChild(p);
            box.appendChild(row);
            box.appendChild(how);
            kind = 'error';
        }
        markRows(box);
        box.className = 'acf-notice acf-message ' + (kind === 'error' ? 'acf-error' : 'acf-ok');
        box.hidden = false;
    }

    // "Zone → Cache Purge → Edit": Cloudflare's token form finds a row by its group name (the middle part) and
    // the level is a checkbox there, so the group becomes a button that copies it for that search box.
    var ROW = /\b(Zone|Account|User)(\s*(?:→|->)\s*)([A-Z][A-Za-z0-9 .&\/-]{0,40}?)(\s*(?:→|->)\s*)(Read|Edit|Purge|Write)\b/g;
    var COPY_ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="9" y="9" width="12" height="12" rx="2"></rect><path d="M5 15V5a2 2 0 0 1 2-2h10"></path></svg>';

    function markRows(root) {
        var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
            acceptNode: function (node) {
                var parent = node.parentNode;
                if (!parent || parent.closest('script, style, textarea, select, option, button, code, pre, .acf-perm-name')) { return NodeFilter.FILTER_REJECT; }
                ROW.lastIndex = 0;
                return ROW.test(node.nodeValue) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT;
            }
        });
        var nodes = [];
        while (walker.nextNode()) { nodes.push(walker.currentNode); }
        nodes.forEach(function (node) {
            var text = node.nodeValue, last = 0, out = document.createDocumentFragment(), m;
            ROW.lastIndex = 0;
            while ((m = ROW.exec(text)) !== null) {
                out.appendChild(document.createTextNode(text.slice(last, m.index) + m[1] + m[2]));
                out.appendChild(copyButton(m[3], m[1]));
                out.appendChild(document.createTextNode(m[4] + m[5]));
                // An Account/User row is not among the Zone permissions of the form: say where it is.
                if (m[1] !== 'Zone') {
                    var where = document.createElement('span');
                    where.className = 'acf-muted acf-perm-scope';
                    where.textContent = ' ' + (m[1] === 'Account' ? i18n.scope_account : i18n.scope_user);
                    out.appendChild(where);
                }
                last = ROW.lastIndex;
            }
            out.appendChild(document.createTextNode(text.slice(last)));
            node.parentNode.replaceChild(out, node);
        });
    }

    function copyButton(group, scope) {
        var hint = i18n.copy_group + (scope === 'Account' ? ' ' + i18n.scope_account : scope === 'User' ? ' ' + i18n.scope_user : '');
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'acf-perm-name';
        button.setAttribute('data-acf-copy', group);
        button.title = hint;
        button.textContent = group;
        button.insertAdjacentHTML('beforeend', COPY_ICON);
        button.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            copyText(group, function () {
                button.classList.add('acf-copied');
                button.title = i18n.copied;
                setTimeout(function () { button.classList.remove('acf-copied'); button.title = hint; }, 1500);
            });
        });
        return button;
    }

    // The manager may run on plain http, where navigator.clipboard is missing: fall back to a hidden textarea.
    function copyText(text, done) {
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done, function () { copyFallback(text, done); });
            return;
        }
        copyFallback(text, done);
    }

    function copyFallback(text, done) {
        var area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        try { if (document.execCommand('copy')) { done(); } } catch (e) {}
        document.body.removeChild(area);
    }

    markRows(document.querySelector('.acf') || body);

    function flash(text, permission) {
        try { sessionStorage.setItem(FLASH, JSON.stringify({ text: text, permission: permission || null })); } catch (e) {}
    }

    try {
        var stored = sessionStorage.getItem(FLASH);
        if (stored) {
            sessionStorage.removeItem(FLASH);
            var parsed = null;
            try { parsed = JSON.parse(stored); } catch (e) {}
            if (parsed && typeof parsed === 'object') { show(parsed.text, 'ok', parsed.permission); } else { show(stored, 'ok'); }
        }
    } catch (e) {}

    // Back from Cloudflare (the token was edited in another tab): check the token again by itself.
    // Editing keeps the token's value, so nothing has to be pasted.
    function away() {
        if (body.hasAttribute('data-acf-manage')) {
            try { sessionStorage.setItem(AWAY, '1'); } catch (e) {}
        }
    }

    function back() {
        var flag = null;
        try { flag = sessionStorage.getItem(AWAY); } catch (e) {}
        if (flag !== '1' || document.visibilityState === 'hidden') { return; }
        try { sessionStorage.removeItem(AWAY); } catch (e) {}
        show(i18n.rechecking, 'ok');
        post('token/check', {}, function () { flash(i18n.rechecked); location.reload(); });
    }

    document.querySelectorAll('[data-acf-cloudflare]').forEach(function (a) { a.addEventListener('click', away); });
    window.addEventListener('focus', back);
    document.addEventListener('visibilitychange', back);

    function post(path, data, done) {
        var form = new URLSearchParams();
        Object.keys(data || {}).forEach(function (key) { form.append(key, data[key]); });
        return fetch(base + '/' + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            body: form
        }).then(function (r) { return r.json(); }).then(function (json) {
            if (!json.ok) {
                // An allowlist that would shut out the person saving it: ask, then save again with the confirmation.
                if (json.errors && json.errors.confirm_lockout && data && !data.confirm_lockout) {
                    if (window.confirm(json.errors.confirm_lockout)) { data.confirm_lockout = '1'; post(path, data, done); }
                    return;
                }
                var errors = json.errors ? Object.keys(json.errors).map(function (k) { return json.errors[k]; }).join(' ') : '';
                show(errors || json.message || i18n.failed, 'error', json.permission);
                return;
            }
            var message = i18n.done;
            if (json.failed) { message = json.zones ? i18n.rules_failed : i18n.failed; }
            if (json.queued) { message = i18n.queued; }
            if (json.fix && json.fix.status === 'read_only') { message = i18n.fix_read_only; }
            if (json.fix && (json.fix.status === 'failed' || json.fix.status === 'unavailable')) { message = (json.fix.error || i18n.fix_failed); }
            if (json.toggle && json.toggle.status !== 'set') { message = json.toggle.error || i18n.failed; }
            if (json.detect && json.detect.message) { message = json.detect.message; }
            // A refusal says itself what happened: no "Done." in front of it.
            if (json.permission && message === i18n.done) { message = ''; }
            flash(message, json.permission);
            if (done) { done(json); } else { location.reload(); }
        }).catch(function () { show(i18n.network, 'error'); });
    }

    function formData(form) {
        var data = {};
        new FormData(form).forEach(function (value, key) { data[key] = value; });
        return data;
    }

    document.querySelectorAll('[data-acf-open]').forEach(function (button) {
        button.addEventListener('click', function () {
            openTab(document.querySelector('[data-acf-tab="' + button.getAttribute('data-acf-open') + '"]'));
            document.querySelector('[data-acf-permissions]').scrollIntoView();
        });
    });

    function openTab(tab) {
        var name = tab.getAttribute('data-acf-tab');
        document.querySelectorAll('[data-acf-tab]').forEach(function (t) { t.setAttribute('aria-selected', t === tab ? 'true' : 'false'); });
        document.querySelectorAll('[data-acf-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-acf-panel') !== name; });
        try { sessionStorage.setItem('acf-tab', name); } catch (e) {}
    }

    document.querySelectorAll('[data-acf-tab]').forEach(function (tab) {
        tab.addEventListener('click', function () { openTab(tab); });
    });

    try {
        var remembered = document.querySelector('[data-acf-tab="' + sessionStorage.getItem('acf-tab') + '"]');
        if (remembered) { openTab(remembered); }
    } catch (e) {}

    document.querySelectorAll('[data-acf-form]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var ask = form.getAttribute('data-acf-confirm');
            if (ask && !window.confirm(ask)) { return; }
            var then = form.getAttribute('data-acf-then');
            post(form.getAttribute('data-acf-form'), formData(form), then ? function () { post(then, {}); } : undefined);
        });
    });

    document.querySelectorAll('[data-acf-post]').forEach(function (button) {
        button.addEventListener('click', function () {
            var data = {};
            try { data = JSON.parse(button.getAttribute('data-acf-data') || '{}'); } catch (e) {}
            var ask = button.getAttribute('data-acf-confirm');
            if (ask && !window.confirm(ask)) { return; }
            post(button.getAttribute('data-acf-post'), data);
        });
    });

    document.querySelectorAll('[data-acf-everything]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (window.confirm(i18n.confirm_everything)) { post('purge-everything', { confirm: '1' }); }
        });
    });

    document.querySelectorAll('[data-acf-rules-remove]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (window.confirm(i18n.confirm_rules_remove)) { post('rules/remove', { confirm: '1' }); }
        });
    });

    document.querySelectorAll('[data-acf-filter]').forEach(function (input) {
        input.addEventListener('input', function () {
            var q = input.value.trim().toLowerCase();
            input.closest('[data-acf-rule-list]').querySelectorAll('[data-acf-rule-row]').forEach(function (tr) {
                tr.hidden = q !== '' && tr.getAttribute('data-acf-rule-row').indexOf(q) === -1;
            });
        });
    });

    var check = document.querySelector('[data-acf-check]');
    if (check) {
        check.addEventListener('submit', function (event) {
            event.preventDefault();
            post('rules/check', formData(check), function (json) {
                try { sessionStorage.removeItem(FLASH); } catch (e) {}
                var out = document.querySelector('[data-acf-check-result]');
                out.textContent = '';
                (json.check.zones || []).forEach(function (z) {
                    var p = document.createElement('p');
                    var badge = document.createElement('span');
                    badge.className = 'acf-badge ' + (z.cached ? 'acf-yes' : 'acf-no');
                    badge.textContent = z.cached ? i18n.cached : i18n.not_cached;
                    var code = document.createElement('code');
                    code.textContent = json.check.path;
                    p.appendChild(badge);
                    p.appendChild(document.createTextNode(' '));
                    p.appendChild(code);
                    p.appendChild(document.createTextNode(' (' + z.zone + '): ' + (i18n['reason_' + z.reason] || z.reason).replace(':entry', z.entry || '')));
                    out.appendChild(p);
                });
                var note = document.createElement('p');
                note.className = 'acf-muted';
                note.textContent = i18n.check_visitors;
                out.appendChild(note);
            });
        });
    }

    var realip = document.querySelector('[data-acf-realip]');
    if (realip) {
        realip.addEventListener('change', function () { post('realip', { enabled: realip.checked ? '1' : '0' }); });
    }
})();
</script>
</body>
</html>
