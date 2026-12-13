<?php

namespace Tests\Feature\Localization;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every translation must exist in both Arabic and English, with the same
 * placeholders, and Arabic text must actually be Arabic (catches copy-pasted English).
 */
class TranslationParityTest extends TestCase
{
    /** Arabic values allowed to contain no Arabic letters (e.g. codes, brand names). */
    /** Values that are the same symbol in every language. */
    private const ARABIC_ALLOWLIST = ['web.common.none'];

    /** @return array<string, array<string, string>> file => flattened keys */
    private function load(string $locale): array
    {
        $result = [];
        foreach (glob(lang_path($locale.'/*.php')) as $file) {
            $result[basename($file, '.php')] = Arr::dot(require $file);
        }

        return $result;
    }

    #[Test]
    public function both_languages_have_the_same_files(): void
    {
        $this->assertSame(array_keys($this->load('en')), array_keys($this->load('ar')));
    }

    #[Test]
    public function both_languages_have_the_same_keys(): void
    {
        $en = $this->load('en');
        $ar = $this->load('ar');

        foreach ($en as $file => $keys) {
            $missingInArabic = array_diff(array_keys($keys), array_keys($ar[$file] ?? []));
            $missingInEnglish = array_diff(array_keys($ar[$file] ?? []), array_keys($keys));

            $this->assertSame([], array_values($missingInArabic), "Missing in lang/ar/{$file}.php");
            $this->assertSame([], array_values($missingInEnglish), "Missing in lang/en/{$file}.php");
        }
    }

    #[Test]
    public function placeholders_match_between_languages(): void
    {
        $en = $this->load('en');
        $ar = $this->load('ar');

        foreach ($en as $file => $keys) {
            foreach ($keys as $key => $englishValue) {
                if (! is_string($englishValue) || ! isset($ar[$file][$key])) {
                    continue;
                }
                $this->assertSame(
                    $this->placeholders($englishValue),
                    $this->placeholders($ar[$file][$key]),
                    "Placeholders differ for {$file}.{$key}",
                );
            }
        }
    }

    #[Test]
    public function no_translation_is_empty(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach ($this->load($locale) as $file => $keys) {
                foreach ($keys as $key => $value) {
                    if (is_array($value)) {
                        continue; // empty arrays such as validation.attributes are allowed
                    }
                    $this->assertNotSame('', trim((string) $value), "Empty translation {$locale}/{$file}.{$key}");
                }
            }
        }
    }

    #[Test]
    public function arabic_values_are_written_in_arabic(): void
    {
        foreach ($this->load('ar') as $file => $keys) {
            foreach ($keys as $key => $value) {
                if (! is_string($value) || in_array("{$file}.{$key}", self::ARABIC_ALLOWLIST, true)) {
                    continue;
                }
                $this->assertMatchesRegularExpression('/\p{Arabic}/u', $value, "lang/ar/{$file}.php [{$key}] is not Arabic: {$value}");
            }
        }
    }

    /** @return list<string> */
    private function placeholders(string $value): array
    {
        preg_match_all('/:([a-z_]+)/i', $value, $matches);
        $names = array_unique($matches[1]);
        sort($names);

        return $names;
    }
}
