@php
    /** @var list<array<string, mixed>> $rows */
    $rows = $getState() ?? [];
    $number = fn (float $n) => rtrim(rtrim(number_format($n, 4, '.', ','), '0'), '.');
    $muted = 'color: var(--gray-500); font-size: .75rem;';
@endphp
<div>
    @if ($rows === [])
        <p style="color: var(--gray-500); font-size: .875rem;">{{ __('messages.lab_test_empty') }}</p>
    @else
        <table class="sf-table">
            <thead>
                <tr>
                    <th>{{ __('fields.measurement') }}</th>
                    <th>{{ __('fields.result') }}</th>
                    <th>{{ __('fields.suitable_range') }}</th>
                    <th>{{ __('fields.previous_result') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <td data-label="{{ __('fields.measurement') }}">
                            <div>
                                <span style="font-weight: 500;">{{ $row['measurement']->getLabel() }}</span>
                                @if ($row['method'])
                                    <div style="{{ $muted }}">{{ $row['method']->getLabel() }}</div>
                                @endif
                            </div>
                        </td>
                        <td data-label="{{ __('fields.result') }}">
                            <div>
                                <div style="display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .5rem;">
                                    <span style="font-weight: 600; font-variant-numeric: tabular-nums;"><bdi>{{ $number($row['value']) }}</bdi></span>
                                    @if ($row['unit'])
                                        <span style="{{ $muted }}"><bdi>{{ $row['unit'] }}</bdi></span>
                                    @endif
                                    @if ($row['level'])
                                        <span style="flex-shrink: 0; white-space: nowrap;"><x-filament::badge :color="$row['level']->getColor()" size="sm">{{ $row['level']->getLabel() }}</x-filament::badge></span>
                                    @endif
                                </div>
                            </div>
                        </td>
                        <td data-label="{{ __('fields.suitable_range') }}">
                            <div>
                                @if ($row['level'] === null)
                                    {{ __('fields.range_not_set') }}
                                @elseif ($row['low_below'] !== null && $row['high_above'] !== null)
                                    {{ __('fields.range_from_to', ['low' => $number($row['low_below']), 'high' => $number($row['high_above'])]) }}
                                @elseif ($row['low_below'] !== null)
                                    {{ __('fields.range_at_least', ['low' => $number($row['low_below'])]) }}
                                @else
                                    {{ __('fields.range_at_most', ['high' => $number($row['high_above'])]) }}
                                @endif
                            </div>
                        </td>
                        <td data-label="{{ __('fields.previous_result') }}">
                            <div>
                                @if ($row['previous'])
                                    <span style="font-variant-numeric: tabular-nums;"><bdi>{{ $number($row['previous']['value']) }}</bdi></span>
                                    <div style="{{ $muted }} white-space: nowrap;"><bdi>{{ $row['previous']['date'] }}</bdi></div>
                                @else
                                    —
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
