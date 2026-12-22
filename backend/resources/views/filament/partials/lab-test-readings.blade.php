@php
    /** @var list<array<string, mixed>> $rows */
    $rows = $getState() ?? [];
    $number = fn (float $n) => rtrim(rtrim(number_format($n, 4, '.', ','), '0'), '.');
    $muted = 'color: var(--gray-500); font-size: .75rem;';
    $cell = 'padding: .625rem .75rem; text-align: start; vertical-align: top;';
@endphp
<div style="overflow-x: auto;">
    @if ($rows === [])
        <p style="color: var(--gray-500); font-size: .875rem;">{{ __('messages.lab_test_empty') }}</p>
    @else
        <table style="width: 100%; border-collapse: collapse; font-size: .875rem;">
            <thead>
                <tr style="{{ $muted }} border-bottom: 1px solid var(--gray-200);">
                    <th style="{{ $cell }} font-weight: 500;">{{ __('fields.measurement') }}</th>
                    <th style="{{ $cell }} font-weight: 500;">{{ __('fields.result') }}</th>
                    <th style="{{ $cell }} font-weight: 500;">{{ __('fields.suitable_range') }}</th>
                    <th style="{{ $cell }} font-weight: 500;">{{ __('fields.previous_result') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr style="{{ $loop->last ? '' : 'border-bottom: 1px solid var(--gray-100);' }}">
                        <td style="{{ $cell }}">
                            <span style="font-weight: 500;">{{ $row['measurement']->getLabel() }}</span>
                            @if ($row['method'])
                                <div style="{{ $muted }}">{{ $row['method']->getLabel() }}</div>
                            @endif
                        </td>
                        <td style="{{ $cell }}">
                            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .5rem;">
                                <span style="font-weight: 600; font-variant-numeric: tabular-nums;"><bdi>{{ $number($row['value']) }}</bdi></span>
                                @if ($row['unit'])
                                    <span style="{{ $muted }}"><bdi>{{ $row['unit'] }}</bdi></span>
                                @endif
                                @if ($row['level'])
                                    <span style="flex-shrink: 0; white-space: nowrap;"><x-filament::badge :color="$row['level']->getColor()" size="sm">{{ $row['level']->getLabel() }}</x-filament::badge></span>
                                @endif
                            </div>
                        </td>
                        <td style="{{ $cell }} {{ $row['level'] ? '' : $muted }}">
                            @if ($row['level'] === null)
                                {{ __('fields.range_not_set') }}
                            @elseif ($row['low_below'] !== null && $row['high_above'] !== null)
                                {{ __('fields.range_from_to', ['low' => $number($row['low_below']), 'high' => $number($row['high_above'])]) }}
                            @elseif ($row['low_below'] !== null)
                                {{ __('fields.range_at_least', ['low' => $number($row['low_below'])]) }}
                            @else
                                {{ __('fields.range_at_most', ['high' => $number($row['high_above'])]) }}
                            @endif
                        </td>
                        <td style="{{ $cell }}">
                            @if ($row['previous'])
                                <span style="font-variant-numeric: tabular-nums;"><bdi>{{ $number($row['previous']['value']) }}</bdi></span>
                                <div style="{{ $muted }} white-space: nowrap;"><bdi>{{ $row['previous']['date'] }}</bdi></div>
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
