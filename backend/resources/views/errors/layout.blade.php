{{-- Error pages stand alone (no built files or database), so they still show when something is broken. --}}
@php
    use App\Support\Localization\Locales;

    $locale = app()->getLocale();
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ Locales::direction($locale) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ __("errors.{$status}.title") }}</title>
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <style>
            body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #fafaf9; color: #1c1917; font-family: Almarai, system-ui, sans-serif; }
            main { box-sizing: border-box; width: calc(100% - 2rem); max-width: 28rem; padding: 2rem 1.5rem; border: 1px solid #e7e5e4; border-top: 4px solid #15803d; border-radius: .75rem; background: #fff; text-align: center; }
            h1 { margin: 1rem 0 0; font-size: 1.375rem; }
            p { margin: .75rem 0 1.5rem; color: #57534e; line-height: 1.6; }
            a { display: inline-flex; min-height: 2.75rem; align-items: center; padding: 0 1.25rem; border-radius: .375rem; background: #15803d; color: #fff; font-weight: 600; text-decoration: none; }
        </style>
    </head>
    <body>
        <main>
            <img src="/brand/mark.svg" alt="" width="56" height="56">
            <h1>{{ __("errors.{$status}.title") }}</h1>
            <p>{{ __("errors.{$status}.text") }}</p>
            <a href="/">{{ __('errors.back') }}</a>
        </main>
    </body>
</html>
