{{-- Shown by resources/js/panel-passkeys.ts when the browser supports passkeys. --}}
<div
    data-passkey-sign-in
    data-submit="{{ route('passkey.login', ['panel' => $panel], false) }}"
    data-unknown="{{ __('web.passkeys.unknown') }}"
    data-failed="{{ __('web.passkeys.failed') }}"
    wire:ignore
    hidden
>
    <div class="sf-sign-in-or">{{ __('web.auth.or') }}</div>
    <x-filament::button color="gray" size="lg" style="width: 100%" icon="heroicon-o-finger-print" type="button">
        {{ __('web.passkeys.sign_in') }}
    </x-filament::button>
    <p role="alert" class="fi-fo-field-wrp-error-message" style="margin-top: .5rem" hidden></p>
</div>
@vite('resources/js/panel-passkeys.ts')
