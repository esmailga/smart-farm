<x-filament-panels::page>
    {{ $this->form }}

    @php($summary = $this->getSummary())
    @php($compliance = $this->getCompliance())
    @php($limit = $this->getSpreadLimit())
    @php($spread = $this->getSpread())
    @php($chosen = $data['conditions'] ?? [])
    @php($singleFarm = filled($data['farm_id'] ?? null))
    @php($stat = 'border: 1px solid var(--gray-200); border-radius: .75rem; padding: 1rem; background: white;')
    @php($muted = 'color: var(--gray-500); font-size: .875rem;')
    @php($cell = 'padding: .5rem .75rem; text-align: start; border-bottom: 1px solid var(--gray-100);')

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: 1rem;">
        @foreach ([
            [__('web.health_reports.cases'), $summary['total']],
            [__('web.health_reports.still_open'), $summary['open']],
            [__('web.health_reports.plants_affected'), $summary['plants']],
            [__('web.health_reports.days_to_close'), $summary['days_to_close'] ?? '—'],
        ] as [$label, $value])
            <div style="{{ $stat }}">
                <div style="{{ $muted }}">{{ $label }}</div>
                <div style="font-size: 1.75rem; font-weight: 600;">{{ $value }}</div>
            </div>
        @endforeach
    </div>

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(20rem, 1fr)); gap: 1.5rem;">
        <x-filament::section :heading="__('web.health_reports.by_severity')">
            @php($max = max(1, collect($summary['by_severity'])->max('count')))
            @foreach ($summary['by_severity'] as $row)
                <div style="display: flex; align-items: center; gap: .75rem; margin-bottom: .5rem;">
                    <span style="width: 6rem; font-size: .875rem;">{{ $row['label'] }}</span>
                    <div style="flex: 1; height: .75rem; border-radius: 9999px; background: var(--gray-100); overflow: hidden;">
                        <div style="height: 100%; width: {{ round($row['count'] / $max * 100) }}%; background: {{ $row['color'] }};"></div>
                    </div>
                    <span style="width: 2.5rem; text-align: end; font-weight: 600;">{{ $row['count'] }}</span>
                </div>
            @endforeach
        </x-filament::section>
        <x-filament::section :heading="__('web.health_reports.by_status')">
            @php($max = max(1, collect($summary['by_status'])->max('count')))
            @foreach ($summary['by_status'] as $row)
                <div style="display: flex; align-items: center; gap: .75rem; margin-bottom: .5rem;">
                    <span style="width: 6rem; font-size: .875rem;">{{ $row['label'] }}</span>
                    <div style="flex: 1; height: .75rem; border-radius: 9999px; background: var(--gray-100); overflow: hidden;">
                        <div style="height: 100%; width: {{ round($row['count'] / $max * 100) }}%; background: var(--primary-500);"></div>
                    </div>
                    <span style="width: 2.5rem; text-align: end; font-weight: 600;">{{ $row['count'] }}</span>
                </div>
            @endforeach
        </x-filament::section>
    </div>

    <x-filament::section :heading="__('web.health_reports.by_condition')"
        :description="$singleFarm
            ? ($limit === null ? __('web.health_reports.follow_help_any') : __('web.health_reports.follow_help', ['count' => $limit]))
            : __('web.health_reports.pick_farm_for_spread')">
        @if (empty($summary['by_condition']))
            <p style="{{ $muted }}">{{ __('web.health_reports.no_cases') }}</p>
        @else
            <table style="width: 100%; font-size: .875rem; border-collapse: collapse;">
                <thead>
                    <tr style="color: var(--gray-500);">
                        <th style="{{ $cell }}">{{ __('web.health_reports.condition') }}</th>
                        <th style="{{ $cell }}">{{ __('web.health_reports.cases') }}</th>
                        <th style="{{ $cell }}">{{ __('web.health_reports.still_open') }}</th>
                        <th style="{{ $cell }}">{{ __('web.health_reports.plants_affected') }}</th>
                        @if ($singleFarm && $limit !== 0)
                            <th style="{{ $cell }}">{{ __('web.health_reports.spread') }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($summary['by_condition'] as $row)
                        <tr>
                            <td style="{{ $cell }} font-weight: 500;">{{ $row['name'] }}</td>
                            <td style="{{ $cell }}">{{ $row['cases'] }}</td>
                            <td style="{{ $cell }}">{{ $row['open'] }}</td>
                            <td style="{{ $cell }}">{{ $row['plants'] }}</td>
                            @if ($singleFarm && $limit !== 0)
                                <td style="{{ $cell }}">
                                    <x-filament::button size="xs" :color="in_array($row['id'], $chosen, true) ? 'primary' : 'gray'"
                                        :outlined="! in_array($row['id'], $chosen, true)"
                                        wire:click="toggleCondition('{{ $row['id'] }}')">
                                        {{ in_array($row['id'], $chosen, true) ? __('web.health_reports.following') : __('web.health_reports.follow') }}
                                    </x-filament::button>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    @if ($spread)
        @livewire(\App\Filament\Org\Widgets\DiseaseSpreadChart::class, ['spread' => $spread], key('spread-'.md5(json_encode($spread))))
    @endif

    <x-filament::section :heading="__('web.health_reports.compliance')" :description="__('web.health_reports.compliance_help')">
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: 1rem; margin-bottom: 1rem;">
            @foreach ([
                [__('web.health_reports.harvest_blocked_now'), $compliance['harvest_blocks']],
                [__('web.health_reports.no_entry_now'), $compliance['no_entry']],
                [__('web.health_reports.treatments_done'), $compliance['applications']],
                [__('web.health_reports.treatments_late'), $compliance['late_applications']],
            ] as [$label, $value])
                <div style="{{ $stat }}">
                    <div style="{{ $muted }}">{{ $label }}</div>
                    <div style="font-size: 1.5rem; font-weight: 600;">{{ $value }}</div>
                </div>
            @endforeach
        </div>
        <h3 style="font-weight: 600; margin-bottom: .5rem;">{{ __('web.health_reports.phi_overrides') }}</h3>
        @if (empty($compliance['phi_overrides']))
            <p style="{{ $muted }}">{{ __('web.health_reports.no_phi_overrides') }}</p>
        @else
            <table style="width: 100%; font-size: .875rem; border-collapse: collapse;">
                <thead>
                    <tr style="color: var(--gray-500);">
                        <th style="{{ $cell }}">{{ __('fields.date') }}</th>
                        <th style="{{ $cell }}">{{ __('fields.farm') }}</th>
                        <th style="{{ $cell }}">{{ __('web.health_reports.place') }}</th>
                        <th style="{{ $cell }}">{{ __('web.health_reports.approved_by') }}</th>
                        <th style="{{ $cell }}">{{ __('web.health_reports.reason') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($compliance['phi_overrides'] as $row)
                        <tr>
                            <td style="{{ $cell }}">{{ $row['date'] }}</td>
                            <td style="{{ $cell }}">{{ $row['farm'] }}</td>
                            <td style="{{ $cell }}">{{ $row['place'] ?? '—' }}</td>
                            <td style="{{ $cell }}">{{ $row['by'] }}</td>
                            <td style="{{ $cell }}">{{ $row['reason'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-panels::page>
