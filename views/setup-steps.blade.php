{{-- How to connect a zone. Shown on Overview until a token and a zone are there, and on every tab that needs a zone. --}}
@php $setup = $d['setup']; @endphp
<ol class="acf-steps" data-acf-setup>
    <li>{{ $t('setup_step_domain') }}</li>
    <li>
        @if ($setup['token'])<span class="acf-badge acf-yes">{{ $t('setup_done') }}</span>@endif
        {{ $t('setup_step_token') }}
        <div class="acf-row">
            <a class="acf-btn" href="{{ $setup['links']['minimal'] }}" target="_blank" rel="noopener noreferrer">{{ $t('setup_link_minimal') }}</a>
            <a class="acf-btn" href="{{ $setup['links']['full'] }}" target="_blank" rel="noopener noreferrer">{{ $t('setup_link_full') }}</a>
            @if (!empty($elsewhere))
                <button type="button" class="acf-btn" data-acf-open="overview">{{ $t('setup_open_permissions') }}</button>
            @endif
        </div>
        <div class="acf-muted">{{ $t('setup_step_token_hint') }}</div>
    </li>
    <li>{{ $t('setup_step_paste') }}</li>
    <li>
        {{ $t('setup_step_zone') }}
        @if ($manage && $setup['token'])
            <div class="acf-row"><button type="button" class="acf-btn acf-primary" data-acf-post="zones/detect">{{ $t('page_zones_detect') }}</button></div>
        @endif
        <div class="acf-muted">{{ $t('setup_step_zone_hint') }}</div>
    </li>
</ol>
