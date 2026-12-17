<x-filament-panels::page>
    @php($instructions = $this->getPaymentInstructions())
    @if (filled($instructions))
        <x-filament::section :heading="__('billing.how_to_pay')" icon="heroicon-o-information-circle">
            <div style="white-space: pre-line;">{{ $instructions }}</div>
        </x-filament::section>
    @endif

    {{ $this->table }}

    <p style="color: var(--gray-500); font-size: .875rem;">{{ __('billing.page_help') }}</p>
</x-filament-panels::page>
