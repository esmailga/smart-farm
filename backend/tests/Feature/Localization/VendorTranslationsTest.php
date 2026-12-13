<?php

namespace Tests\Feature\Localization;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Filament ships Arabic translations, but some newer strings are missing upstream and
 * would silently show in English. Every one must be covered, by Filament or by our
 * overrides in lang/vendor/filament-*.
 */
class VendorTranslationsTest extends TestCase
{
    #[Test]
    public function every_filament_string_exists_in_arabic(): void
    {
        $missing = [];
        $checked = 0;

        foreach (app('translator')->getLoader()->namespaces() as $namespace => $path) {
            if (! str_starts_with($namespace, 'filament')) {
                continue;
            }
            foreach (glob($path.'/en/*.php') as $file) {
                $group = basename($file, '.php');
                foreach (Arr::dot(require $file) as $key => $value) {
                    if (is_array($value)) {
                        continue;
                    }
                    $checked++;
                    if (! trans()->hasForLocale("{$namespace}::{$group}.{$key}", 'ar')) {
                        $missing[] = "{$namespace}::{$group}.{$key}";
                    }
                }
            }
        }

        $this->assertGreaterThan(300, $checked);
        $this->assertSame([], $missing, 'Missing Arabic Filament strings; add them under lang/vendor/');
    }

    #[Test]
    public function our_vendor_overrides_keep_placeholders_and_are_arabic(): void
    {
        foreach (glob(lang_path('vendor/*/ar/*.php')) as $file) {
            $namespace = basename(dirname($file, 2));
            $group = basename($file, '.php');

            foreach (Arr::dot(require $file) as $key => $arabic) {
                $english = trans("{$namespace}::{$group}.{$key}", [], 'en');
                $this->assertMatchesRegularExpression('/\p{Arabic}/u', $arabic, "{$namespace}::{$group}.{$key}");
                preg_match_all('/:([a-z_]+)/', $english, $en);
                preg_match_all('/:([a-z_]+)/', $arabic, $ar);
                $this->assertEqualsCanonicalizing(array_unique($en[1]), array_unique($ar[1]), "{$namespace}::{$group}.{$key}");
            }
        }
    }
}
