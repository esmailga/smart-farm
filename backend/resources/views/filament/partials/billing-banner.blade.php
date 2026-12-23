@if (count($farms) > 0)
    @php($readOnly = collect($farms)->contains('read_only', true))
    <div role="status" style="margin-bottom: 1rem; border-radius: .5rem; padding: .5rem .875rem; font-size: .875rem; {{ $readOnly ? 'background:#fef2f2;border:1px solid #fecaca;color:#991b1b;' : 'background:#fffbeb;border:1px solid #fde68a;color:#78350f;' }}">
        <div style="display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: .25rem 1rem;">
            @if (count($farms) === 1)
                <span><strong>{{ $farms[0]['name'] }}:</strong> {{ $farms[0]['message'] }}</span>
            @else
                {{-- One line for all of them, so that the page itself stays in view on a phone. --}}
                <details style="min-width: 0;">
                    <summary style="cursor: pointer; font-weight: 600;">{{ __('billing.banner.several', ['count' => count($farms)]) }}</summary>
                    <ul style="margin-top: .375rem; display: grid; gap: .375rem;">
                        @foreach ($farms as $farm)
                            <li><strong>{{ $farm['name'] }}:</strong> {{ $farm['message'] }}</li>
                        @endforeach
                    </ul>
                </details>
            @endif
            <a href="{{ \App\Filament\Org\Pages\Billing::getUrl() }}" style="text-decoration: underline; font-weight: 600;">{{ __('billing.banner.renew') }}</a>
        </div>
    </div>
@endif
