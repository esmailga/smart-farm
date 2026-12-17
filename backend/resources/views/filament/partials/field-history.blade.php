@php
    /** @var array{count: int, entries: list<array<string, mixed>>} $history */
    $history = $getState();
    $muted = 'color: var(--gray-500); font-size: .75rem;';
@endphp
<div>
    @if ($history['entries'] === [])
        <p style="color: var(--gray-500); font-size: .875rem;">{{ __("history.empty.{$category}") }}</p>
    @else
        <ul style="font-size: .875rem;">
            @foreach ($history['entries'] as $entry)
                @if (($entry['kind'] ?? null) === 'equipment' && ($history['entries'][$loop->index - 1]['kind'] ?? null) !== 'equipment')
                    <li style="padding: .75rem 0 .25rem; font-weight: 500;">{{ __('history.equipment') }}</li>
                @endif
                <li style="display: flex; gap: 1rem; padding: .5rem 0; {{ ($entry['kind'] ?? null) === 'plan' ? 'background: var(--gray-50); padding-inline: .75rem; border-radius: .5rem;' : '' }} {{ $loop->last ? '' : 'border-bottom: 1px solid var(--gray-100);' }}">
                    @if (! in_array($entry['kind'] ?? null, ['equipment', 'plan'], true))
                        <span style="width: 6rem; flex-shrink: 0; color: var(--gray-500); font-variant-numeric: tabular-nums;" dir="ltr">{{ $entry['date'] }}</span>
                    @endif
                    <div style="flex: 1; min-width: 0; display: flex; flex-direction: column; gap: .125rem;">
                        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .5rem;">
                            <span style="font-weight: 600; {{ ($entry['warning'] ?? false) ? 'color: var(--danger-600);' : '' }}">{{ $entry['title'] }}</span>
                            @foreach ($entry['details'] as $detail)
                                <x-filament::badge color="gray" size="sm">{{ $detail }}</x-filament::badge>
                            @endforeach
                        </div>
                        @if (filled($entry['area'] ?? null) || filled($entry['by'] ?? null))
                            <div style="{{ $muted }}">
                                {{ $entry['area'] ?? '' }}@if (filled($entry['area'] ?? null) && filled($entry['by'] ?? null)) · @endif{{ filled($entry['by'] ?? null) ? __('history.by', ['name' => $entry['by']]) : '' }}
                            </div>
                        @endif
                        @foreach ($entry['applications'] ?? [] as $application)
                            <div style="font-size: .75rem;">{{ __('history.treatment_given', ['date' => $application['date'], 'products' => $application['products'] ?: '—']) }}</div>
                        @endforeach
                        @if (filled($entry['body'] ?? null))
                            <p style="color: var(--gray-600);">{{ $entry['body'] }}</p>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
        @if ($history['count'] > count($history['entries']))
            <p style="{{ $muted }} margin-top: .5rem;">{{ __('history.more', ['shown' => count($history['entries']), 'count' => $history['count']]) }}</p>
        @endif
    @endif
</div>
