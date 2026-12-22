@php
    $muted = 'color: var(--gray-500); font-size: .75rem;';
@endphp
<x-filament-widgets::widget>
    @if ($rows !== [])
        <x-filament::section icon="heroicon-o-clock" icon-color="warning" collapsible>
            <x-slot name="heading">{{ __('sections.overdue_tests') }} ({{ count($rows) }})</x-slot>
            <ul style="max-height: 20rem; overflow-y: auto; font-size: .875rem;">
                @foreach ($rows as $row)
                    @php($test = $row['test'])
                    <li style="{{ $loop->first ? '' : 'border-top: 1px solid var(--gray-100);' }}">
                        <a href="{{ \App\Filament\Org\Resources\LabTestResource::getUrl('view', ['record' => $test]) }}"
                            style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .25rem 1rem; padding: .75rem 0;">
                            <span style="min-width: 0;">
                                <span style="font-weight: 500;">{{ $test->kind->getLabel() }} · <bdi>{{ $test->place() }}</bdi></span>
                                <span style="display: block; {{ $muted }}"><bdi>{{ $test->farm->name }}</bdi>@if ($crops[$test->crop_id] ?? null) · <bdi>{{ $crops[$test->crop_id] }}</bdi>@endif</span>
                            </span>
                            <span style="{{ $muted }}">
                                {{ $row['reason'] === 'request'
                                    ? __('fields.overdue_request', ['date' => $row['due_on']->translatedFormat('j F Y')])
                                    : __('fields.overdue_interval', ['last' => $test->sampled_on->translatedFormat('j F Y'), 'date' => $row['due_on']->translatedFormat('j F Y')]) }}
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
