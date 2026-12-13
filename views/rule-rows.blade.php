{{-- Rows of one rule list. Each row's button flips the outcome: (✕) takes the part out of the expression, (+) adds one. --}}
@if ($rows !== [])
    <table>
        <tbody>
        @foreach ($rows as $row)
            <tr data-acf-rule-row="{{ strtolower($row['value'] . ' ' . ($row['title'] ?? '')) }}">
                <td>
                    @if ($row['kind'] !== 'paths')<span class="acf-tag">{{ $t('rules_kind_' . $row['kind']) }}</span>@endif
                    <code>{{ $row['value'] }}</code>
                    @if (($row['title'] ?? '') !== '')<span class="acf-muted">{{ $row['title'] }}</span>@endif
                    @if (!empty($row['reason']))<span class="acf-tag">{{ $t('rules_suggested_reason_' . $row['reason']) }}</span>@endif
                    @if (!empty($row['kept']))<span class="acf-tag">{{ $t('rules_cached_kept') }}</span>@endif
                    @foreach ($row['sources'] as $source)<span class="acf-tag">{{ $source }}</span>@endforeach
                </td>
                <td><span class="acf-badge acf-{{ $cached ? 'yes' : 'no' }}">{{ $cached ? $t('rules_cached') : $t('rules_not_cached') }}</span></td>
                <td>
                    @if (!empty($row['locked']))
                        <span class="acf-muted" title="{{ $t('rules_part_locked') }}">{{ $t('rules_part_locked_short') }}</span>
                    @elseif ($manage)
                        <button type="button" class="acf-btn acf-part" data-acf-post="rules/part"
                                data-acf-data="{{ json_encode(['op' => $row['op'], 'kind' => $row['kind'], 'value' => $row['value']]) }}"
                                title="{{ $t('rules_part_' . $row['op']) }}" aria-label="{{ $t('rules_part_' . $row['op']) }}">{{ $row['in_rule'] ? '✕' : '+' }}</button>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif
