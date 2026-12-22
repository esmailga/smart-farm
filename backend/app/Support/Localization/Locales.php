<?php

namespace App\Support\Localization;

/**
 * Supported interface languages. Arabic is the default for the Yemen market.
 */
final class Locales
{
    public const DEFAULT = 'ar';

    /** @var array<string, array{name: string, dir: 'rtl'|'ltr'}> */
    public const SUPPORTED = [
        'ar' => ['name' => 'العربية', 'dir' => 'rtl'],
        'en' => ['name' => 'English', 'dir' => 'ltr'],
    ];

    public static function isSupported(?string $locale): bool
    {
        return $locale !== null && array_key_exists($locale, self::SUPPORTED);
    }

    public static function direction(?string $locale = null): string
    {
        return self::SUPPORTED[$locale ?? app()->getLocale()]['dir'] ?? 'ltr';
    }

    /** Locale for number formatting: Western digits in both languages, like the web app. */
    public static function numbers(): string
    {
        return app()->getLocale().'@numbers=latn';
    }

    /** What goes between the items of a list in the interface language. */
    public static function listSeparator(): string
    {
        return app()->getLocale() === 'ar' ? '، ' : ', ';
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::SUPPORTED);
    }
}
