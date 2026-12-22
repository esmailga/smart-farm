<x-filament-panels::page>
    @php($instructions = $this->getPaymentInstructions())
    @if (filled($instructions))
        <x-filament::section :heading="__('billing.how_to_pay')" icon="heroicon-o-information-circle">
            <div style="white-space: pre-line;">{{ $instructions }}</div>
        </x-filament::section>
    @endif

    {{ $this->table }}

    @php($plans = $this->getPlans())
    @if (count($plans))
        <x-filament::section id="plans" :heading="__('billing.plans_heading')" icon="heroicon-o-shopping-cart"
            :description="$this->getNeedLabel() ? __('billing.plans_need', ['type' => $this->getNeedLabel()]) : __('billing.plans_help')">
            <div style="display: grid; gap: .75rem; grid-template-columns: repeat(auto-fill, minmax(15rem, 1fr));">
                @foreach ($plans as $plan)
                    <div style="border: 1px solid {{ $plan['highlight'] ? 'var(--primary-500)' : 'var(--gray-200)' }}; border-radius: .75rem; padding: .875rem; {{ $plan['highlight'] ? 'box-shadow: 0 0 0 1px var(--primary-500);' : '' }}">
                        <div style="font-size: .75rem; color: var(--gray-500);">{{ $plan['kind'] }}</div>
                        <div style="font-weight: 600;">{{ $plan['name'] }}</div>
                        <div style="font-size: .875rem;">{{ $plan['price'] }}</div>
                        @if (filled($plan['description']))
                            <p style="font-size: .8125rem; color: var(--gray-500); margin-top: .25rem;">{{ $plan['description'] }}</p>
                        @endif
                        @if (count($plan['includes']))
                            <div style="display: flex; gap: .25rem; flex-wrap: wrap; margin-top: .5rem;">
                                @foreach ($plan['includes'] as $include)
                                    <x-filament::badge :color="$plan['highlight'] ? 'primary' : 'gray'">{{ __('billing.includes', ['type' => $include]) }}</x-filament::badge>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    <p style="color: var(--gray-500); font-size: .875rem;">{{ __('billing.page_help') }}</p>
</x-filament-panels::page>
