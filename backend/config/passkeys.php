<?php

// Passkeys: signing in with Face ID, a fingerprint or the phone's screen lock (laravel/passkeys).
$url = rtrim((string) env('APP_URL', 'http://localhost'), '/');

return [

    /*
     * The domain passkeys belong to, by default the one in APP_URL. A saved passkey only ever works
     * on this domain and its subdomains, so changing it means everyone has to save theirs again.
     */
    'relying_party_id' => env('PASSKEYS_DOMAIN') ?: (parse_url($url, PHP_URL_HOST) ?: 'localhost'),

    // Addresses the app is opened at, separated by commas. Phones need https (localhost is exempt).
    'allowed_origins' => array_values(array_filter(array_map(
        fn (string $origin): string => rtrim(trim($origin), '/'),
        explode(',', (string) (env('PASSKEYS_ORIGINS') ?: $url)),
    ))),

    // Derives the account identifier kept on the phone, so that it says nothing about the person.
    'user_handle_secret' => env('PASSKEYS_USER_HANDLE_SECRET') ?: env('APP_KEY'),

    // How long a person has to answer their phone's prompt, in milliseconds.
    'timeout' => 60000,

    'guard' => 'web',

    'middleware' => ['web'],

    // Saving or removing a passkey asks for the password again when it was not given recently.
    'management_middleware' => ['password.confirm'],

    // Wide, because everyone on a farm (or a mobile network) can share one address. The prefix keeps
    // these requests out of the count for password sign-ins.
    'throttle' => 'throttle:60,1,passkeys',

    'redirect' => '/dashboard',

];
