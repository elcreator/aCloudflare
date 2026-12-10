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
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $t('module_title') }}</title>
    @if ($evoUi)
        @include('evo::partials.assets')
    @endif
    <style>
        .acf { font: 14px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #1f2933; margin: 0; padding: 16px 20px 40px; background: #f5f6f8; }
        .acf h1 { font-size: 20px; margin: 0 0 12px; }
        .acf h2 { font-size: 15px; margin: 0 0 10px; }
        .acf-tabs { display: flex; gap: 2px; border-bottom: 1px solid #d5d9df; margin-bottom: 16px; flex-wrap: wrap; }
        .acf-tabs button { border: 0; background: none; padding: 8px 14px; cursor: pointer; font: inherit; color: #52606d; border-bottom: 2px solid transparent; }
        .acf-tabs button[aria-selected="true"] { color: #1f2933; border-bottom-color: #f38020; font-weight: 600; }
        .acf-panel[hidden] { display: none; }
        .acf-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 16px; }
        .acf-card { background: #fff; border: 1px solid #e1e4e8; border-radius: 6px; padding: 14px 16px; }
        .acf-wide { grid-column: 1 / -1; }
        .acf dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 12px; margin: 0; }
        .acf dt { color: #52606d; }
        .acf dd { margin: 0; word-break: break-word; }
        .acf table { width: 100%; border-collapse: collapse; }
        .acf th, .acf td { text-align: left; padding: 5px 6px; border-bottom: 1px solid #eef0f2; vertical-align: top; }
        .acf th { color: #52606d; font-weight: 600; }
        .acf pre { white-space: pre-wrap; word-break: break-all; background: #f5f6f8; padding: 8px; border-radius: 4px; margin: 0 0 10px; }
        .acf code { font-family: ui-monospace, Consolas, monospace; font-size: 12.5px; }
        .acf textarea, .acf input[type=text], .acf input[type=password] { width: 100%; box-sizing: border-box; font: inherit; padding: 6px 8px; border: 1px solid #c3c9d0; border-radius: 4px; }
        .acf textarea { min-height: 80px; font-family: ui-monospace, Consolas, monospace; font-size: 12.5px; }
        .acf .acf-row { display: flex; gap: 8px; align-items: center; margin-top: 8px; flex-wrap: wrap; }
        .acf button.acf-btn { font: inherit; padding: 6px 12px; border-radius: 4px; border: 1px solid #c3c9d0; background: #fff; cursor: pointer; }
        .acf button.acf-primary { background: #f38020; border-color: #f38020; color: #fff; }
        .acf button.acf-danger { background: #c0392b; border-color: #c0392b; color: #fff; }
        .acf button:disabled { opacity: .55; cursor: not-allowed; }
        .acf .acf-muted { color: #7b8794; }
        .acf .acf-badge { display: inline-block; padding: 1px 7px; border-radius: 10px; font-size: 12px; background: #e4e7eb; }
        .acf .acf-yes, .acf .acf-done { background: #d5f5e3; color: #1e6b3a; }
        .acf .acf-no, .acf .acf-failed { background: #fbe3e1; color: #9b2c22; }
        .acf .acf-unknown, .acf .acf-queued, .acf .acf-running { background: #fff3cd; color: #7a5b00; }
        .acf .acf-notice { padding: 8px 12px; border-radius: 4px; margin: 0 0 12px; background: #fff3cd; color: #5c4400; }
        .acf .acf-error { background: #fbe3e1; color: #7d241b; }
        .acf .acf-ok { background: #d5f5e3; color: #1e5c34; }
        .acf .acf-message[hidden] { display: none; }
    </style>
</head>
<body class="acf {{ $theme['classes'] ?? '' }}" data-base-url="{{ $baseUrl }}" data-csrf="{{ $csrf }}">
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
    @foreach (['overview', 'rules', 'doctor', 'security', 'analytics'] as $tab)
        <button type="button" role="tab" data-acf-tab="{{ $tab }}" aria-selected="{{ $tab === 'overview' ? 'true' : 'false' }}">{{ $t('tab_' . $tab) }}</button>
    @endforeach
</nav>

<section class="acf-panel" data-acf-panel="overview">
    <div class="acf-grid">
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

        <div class="acf-card">
            <h2>{{ $t('page_features') }}</h2>
            <table>
                <thead><tr><th>{{ $t('page_feature') }}</th><th>{{ $t('page_permission') }}</th><th></th></tr></thead>
                <tbody>
                @foreach ($d['features'] as $feature => $needs)
                    @php $granted = $check === null ? null : (bool) ($check['features'][$feature] ?? false); @endphp
                    <tr>
                        <td>{{ $t('feature_' . $feature) }}</td>
                        <td class="acf-muted">{{ implode(', ', array_map(static fn ($p) => $d['permissions'][$p] ?? $p, $needs)) }}</td>
                        <td><span class="acf-badge acf-{{ $state($granted) }}">{{ $t('state_' . $state($granted)) }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>

        @if ($manage)
            <div class="acf-card">
                <h2>{{ $t('page_token_save') }}</h2>
                @if ($token['shadowed'])
                    <p class="acf-notice">{{ $t('page_token_shadowed') }}</p>
                @endif
                @if ($token['can_save'])
                    <form data-acf-form="token" autocomplete="off">
                        <input type="password" name="token" autocomplete="new-password" aria-label="{{ $t('page_token') }}">
                        <div class="acf-row">
                            <button type="submit" class="acf-btn acf-primary">{{ $t('page_save') }}</button>
                            <span class="acf-muted">{{ $t('page_token_file', ['file' => $token['file']]) }}</span>
                        </div>
                    </form>
                @else
                    <p class="acf-muted">{{ $t('token_file_missing') }}</p>
                @endif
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
                    <div class="acf-row"><button type="submit" class="acf-btn">{{ $t('page_save') }}</button></div>
                @endif
            </form>
            <p class="acf-muted">{{ $d['zones']['file'] }}</p>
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
                <dd><code>{{ $site['peer'] ?? '' }}</code> <span class="acf-badge acf-{{ !empty($site['peer_is_cloudflare']) ? 'yes' : 'no' }}">{{ !empty($site['peer_is_cloudflare']) ? 'Cloudflare' : $t('page_not_cloudflare') }}</span></dd>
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
            @elseif ($manage)
                <div class="acf-row">
                    <button type="button" class="acf-btn acf-primary" data-acf-post="rules/apply">{{ $t('rules_apply') }}</button>
                    <button type="button" class="acf-btn acf-danger" data-acf-rules-remove>{{ $t('rules_remove') }}</button>
                </div>
            @endif
        </div>

        @foreach ($rules['zones'] as $zone)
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
                <h2>{{ $t('rules_expression', ['length' => $zone['length']]) }}</h2>
                <pre><code data-acf-expression>{{ $zone['expression'] }}</code></pre>
                <h2>{{ $t('rules_sources') }}</h2>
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
                            <textarea name="{{ $kind }}" spellcheck="false" @disabled(!$manage)>{{ implode("\n", $rules['user'][$kind]) }}</textarea>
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
                    <p class="acf-notice" data-acf-read-only>{{ $t('doctor_read_only') }}</p>
                @endif
                @if ($zone['items'] !== [])
                    <table>
                        <thead><tr><th>{{ $t('doctor_setting') }}</th><th>{{ $t('doctor_value') }}</th><th></th><th></th></tr></thead>
                        <tbody>
                        @foreach ($zone['items'] as $item)
                            @php $badge = ['ok' => 'yes', 'warn' => 'unknown', 'bad' => 'no', 'unavailable' => ''][$item['status']] ?? ''; @endphp
                            <tr>
                                <td><strong>{{ $item['title'] }}</strong><div class="acf-muted">{{ $item['why'] }}</div></td>
                                <td><code>{{ is_scalar($item['value']) ? (string) $item['value'] : '-' }}</code></td>
                                <td><span class="acf-badge acf-{{ $badge }}">{{ $t('doctor_status_' . $item['status']) }}</span></td>
                                <td>
                                    @if ($item['fixable'])
                                        <button type="button" class="acf-btn" data-acf-post="doctor/fix" data-acf-data="{{ json_encode(['zone' => $zone['zone'], 'key' => $item['key']]) }}">{{ $t('doctor_fix', ['value' => (string) $item['fix']]) }}</button>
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
                <table>
                    <thead><tr><th>{{ $t('doctor_template') }}</th><th>{{ $t('doctor_reasons') }}</th><th>{{ $t('doctor_documents') }}</th></tr></thead>
                    <tbody>
                    @foreach ($doctor['templates']['templates'] as $template)
                        <tr>
                            <td>#{{ $template['id'] }} {{ $template['name'] }}</td>
                            <td>@foreach ($template['reasons'] as $reason)<div>{{ $t('doctor_reason_' . $reason['reason']) }} <code>{{ $reason['via'] }}</code></div>@endforeach</td>
                            <td>
                                {{ $template['documents'] }}
                                @foreach ($template['sample'] as $doc)<div class="acf-muted">{{ $doc['id'] }} <code>{{ $doc['url'] ?? '' }}</code> {{ $doc['title'] }}</div>@endforeach
                            </td>
                        </tr>
                    @endforeach
                    @foreach ($doctor['templates']['documents'] as $doc)
                        <tr>
                            <td>{{ $t('doctor_document', ['id' => $doc['id']]) }} <code>{{ $doc['url'] ?? '' }}</code></td>
                            <td>@foreach ($doc['reasons'] as $reason)<div>{{ $t('doctor_reason_' . $reason['reason']) }} <code>{{ $reason['via'] }}</code></div>@endforeach</td>
                            <td>1</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
</section>

@foreach (['security', 'analytics'] as $tab)
    <section class="acf-panel" data-acf-panel="{{ $tab }}" hidden>
        <div class="acf-card"><p class="acf-muted">{{ $t('page_tab_later') }}</p></div>
    </section>
@endforeach

<script type="application/json" id="acf-i18n">{!! json_encode([
    'confirm_everything' => $t('page_confirm_everything'),
    'confirm_rules_remove' => $t('rules_confirm_remove'),
    'queued' => $t('rules_user_queued'),
    'rules_failed' => $t('rules_failed'),
    'done' => $t('page_done'),
    'failed' => $t('page_failed'),
    'network' => $t('page_network_error'),
    'fix_read_only' => $t('doctor_fix_read_only'),
    'fix_failed' => $t('doctor_fix_failed'),
], $json) !!}</script>
<script>
(function () {
    var body = document.body;
    var base = body.getAttribute('data-base-url');
    var csrf = body.getAttribute('data-csrf');
    var i18n = JSON.parse(document.getElementById('acf-i18n').textContent);
    var box = document.getElementById('acf-message');
    var FLASH = 'acf-flash';

    function show(text, kind) {
        box.textContent = text;
        box.className = 'acf-notice acf-message ' + (kind === 'error' ? 'acf-error' : 'acf-ok');
        box.hidden = false;
    }

    try {
        var flash = sessionStorage.getItem(FLASH);
        if (flash) { sessionStorage.removeItem(FLASH); show(flash, 'ok'); }
    } catch (e) {}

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
                var errors = json.errors ? Object.keys(json.errors).map(function (k) { return json.errors[k]; }).join(' ') : '';
                show(errors || json.message || i18n.failed, 'error');
                return;
            }
            var message = i18n.done;
            if (json.failed) { message = json.zones ? i18n.rules_failed : i18n.failed; }
            if (json.queued) { message = i18n.queued; }
            if (json.fix && json.fix.status === 'read_only') { message = i18n.fix_read_only; }
            if (json.fix && (json.fix.status === 'failed' || json.fix.status === 'unavailable')) { message = (json.fix.error || i18n.fix_failed); }
            try { sessionStorage.setItem(FLASH, message); } catch (e) {}
            if (done) { done(json); } else { location.reload(); }
        }).catch(function () { show(i18n.network, 'error'); });
    }

    function formData(form) {
        var data = {};
        new FormData(form).forEach(function (value, key) { data[key] = value; });
        return data;
    }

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
            post(form.getAttribute('data-acf-form'), formData(form));
        });
    });

    document.querySelectorAll('[data-acf-post]').forEach(function (button) {
        button.addEventListener('click', function () {
            var data = {};
            try { data = JSON.parse(button.getAttribute('data-acf-data') || '{}'); } catch (e) {}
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

    var realip = document.querySelector('[data-acf-realip]');
    if (realip) {
        realip.addEventListener('change', function () { post('realip', { enabled: realip.checked ? '1' : '0' }); });
    }
})();
</script>
</body>
</html>
