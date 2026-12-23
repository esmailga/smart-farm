{{-- The logo's symbol with the panel's own name. --}}
<span class="sf-brand">
    <img src="{{ asset('brand/mark.svg') }}" alt="" class="sf-brand-light">
    <img src="{{ asset('brand/mark-white.svg') }}" alt="" class="sf-brand-dark">
    <span>{{ filament()->getBrandName() }}</span>
</span>
