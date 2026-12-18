{{-- "This needs one more token row": a button to the token in Cloudflare and the row to add. Takes $row (TokenPermissions key). --}}
@php $fix = \Elcreator\aCloudflare\Api\TokenPermissions::fix($row); @endphp
@if ($fix !== null)
    <span class="acf-perm-fix" data-acf-perm-fix="{{ $fix['key'] }}">
        <a class="acf-btn" href="{{ $fix['edit'] }}" target="_blank" rel="noopener noreferrer" data-acf-cloudflare>{{ $t('perm_edit_token') }}</a>
        @if ($manage ?? false)
            <button type="button" class="acf-btn" data-acf-post="token/check">{{ $t('page_check_now') }}</button>
        @endif
        <span class="acf-muted">{{ $t('perm_add_row', ['row' => $fix['label']]) }}</span>
    </span>
@endif
