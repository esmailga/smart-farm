@if (count($farms) > 0)
    <div role="status" style="display: grid; gap: .5rem; margin-bottom: 1rem;">
        @foreach ($farms as $farm)
            <div style="border-radius: .5rem; padding: .625rem .875rem; font-size: .875rem; {{ $farm['read_only'] ? 'background:#fef2f2;border:1px solid #fecaca;color:#991b1b;' : 'background:#fffbeb;border:1px solid #fde68a;color:#78350f;' }}">
                <strong>{{ $farm['name'] }}:</strong> {{ $farm['message'] }}
                @if (\App\Filament\Org\Pages\Billing::canAccess())
                    <a href="{{ \App\Filament\Org\Pages\Billing::getUrl() }}" style="text-decoration: underline; font-weight: 600;">{{ __('billing.banner.renew') }}</a>
                @endif
            </div>
        @endforeach
    </div>
@endif
