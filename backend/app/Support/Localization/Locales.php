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

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::SUPPORTED);
    }
}
