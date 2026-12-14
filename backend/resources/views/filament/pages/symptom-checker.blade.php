<x-filament-panels::page>
    {{ $this->form }}

    @php($results = $this->getResults())
    @php($separator = app()->getLocale() === 'ar' ? '، ' : ', ')
    <x-filament::section :heading="__('web.symptom_checker.results')">
        @if (empty($data['symptoms']))
            <p style="color: var(--gray-500); font-size: .875rem;">{{ __('web.symptom_checker.pick_symptoms') }}</p>
        @elseif (empty($results))
            <p style="color: var(--gray-500); font-size: .875rem;">{{ __('web.symptom_checker.no_match') }}</p>
        @else
            <div style="display: flex; flex-direction: column; gap: 1rem;">
                @foreach ($results as $result)
                    <div style="border: 1px solid var(--gray-200); border-radius: .5rem; padding: 1rem;">
                        <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem;">
                            <x-filament::link :href="$result['url']" weight="semibold" size="lg">{{ $result['name'] }}</x-filament::link>
                            <div style="display: flex; flex-wrap: wrap; gap: .5rem;">
                                <x-filament::badge color="gray">{{ $result['type'] }}</x-filament::badge>
                                @if ($result['needs_review'])
                                    <x-filament::badge color="warning">{{ __('fields.needs_review') }}</x-filament::badge>
                                @endif
                                <x-filament::badge :color="$result['score'] >= 60 ? 'success' : ($result['score'] >= 30 ? 'warning' : 'gray')">
                                    {{ __('web.symptom_checker.match', ['score' => $result['score']]) }}
                                </x-filament::badge>
                            </div>
                        </div>
                        <div style="margin-top: .75rem; height: .5rem; border-radius: 9999px; background: var(--gray-100); overflow: hidden;">
                            <div style="height: 100%; width: {{ $result['score'] }}%; background: var(--primary-500);"></div>
                        </div>
                        <div style="margin-top: .75rem; font-size: .875rem;">
                            <strong>{{ __('web.symptom_checker.matched') }}:</strong> {{ implode($separator, $result['matched']) }}
                        </div>
                        @if (! empty($result['missing']))
                            <div style="margin-top: .25rem; font-size: .875rem; color: var(--gray-600);">
                                <strong>{{ __('web.symptom_checker.check_for') }}:</strong> {{ implode($separator, $result['missing']) }}
                            </div>
                        @endif
                    </div>
                @endforeach
                <p style="font-size: .75rem; color: var(--gray-500);">{{ __('web.symptom_checker.disclaimer') }}</p>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
