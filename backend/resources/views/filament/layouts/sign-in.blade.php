@php
    use App\Support\Localization\Locales;
    use Filament\Support\Facades\FilamentView;
    use Filament\View\PanelsRenderHook;

    $scopes = $livewire?->getRenderHookScopes();
@endphp

{{-- The web app's sign-in screen (Components/SignInLayout.tsx) for the panels. Styled in css/sign-in.css. --}}
<x-filament-panels::layout.base :livewire="$livewire">
    <div class="sf-sign-in">
        {{ FilamentView::renderHook(PanelsRenderHook::SIMPLE_LAYOUT_START, scopes: $scopes) }}
        <div class="sf-sign-in-brand">
            <img src="{{ asset('brand/logo-'.app()->getLocale().'-white.svg') }}" alt="{{ __('app.name') }}" class="sf-sign-in-logo">
            <div class="sf-sign-in-about">
                <h2>{{ __('web.auth.headline') }}</h2>
                <p>{{ __('web.tagline') }}</p>
                @include('filament.partials.sign-in-features')
            </div>
            <div class="sf-sign-in-mosaic"></div>
        </div>
        <div class="sf-sign-in-side">
            <nav aria-label="{{ __('web.language') }}" class="sf-sign-in-languages">
                @foreach (Locales::SUPPORTED as $code => $locale)
                    <a href="{{ request()->fullUrlWithQuery(['lang' => $code]) }}" lang="{{ $code }}" dir="{{ Locales::direction($code) }}" @if ($code === app()->getLocale()) aria-current="true" @endif>{{ $locale['name'] }}</a>
                @endforeach
            </nav>
            <main class="sf-sign-in-card">{{ $slot }}</main>
            <p class="sf-sign-in-foot"><a href="{{ route('password.request') }}" style="text-decoration: underline">{{ __('web.auth.forgot') }}</a></p>
        </div>
        {{ FilamentView::renderHook(PanelsRenderHook::SIMPLE_LAYOUT_END, scopes: $scopes) }}
    </div>
</x-filament-panels::layout.base>
