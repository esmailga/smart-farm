<?php

namespace Tests\Feature\Localization;

use App\Support\Concerns\TranslatableEnum;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

/**
 * Every translation key used in the code must exist in Arabic AND English.
 * Missing keys would show raw text like "fields.name" to users.
 */
class TranslationUsageTest extends TestCase
{
    #[Test]
    public function php_and_blade_keys_exist_in_both_languages(): void
    {
        $keys = [];
        foreach ([app_path(), resource_path('views')] as $dir) {
            foreach (File::allFiles($dir) as $file) {
                preg_match_all("/(?:__|trans|trans_choice|@lang)\\(\\s*'([a-z_]+\\.[A-Za-z0-9_.]+)'/", $file->getContents(), $m);
                foreach ($m[1] as $key) {
                    if (! str_ends_with($key, '.')) {
                        $keys[$key][] = $file->getRelativePathname();
                    }
                }
            }
        }

        $this->assertNotEmpty($keys);
        $this->assertKeysExist($keys);
    }

    #[Test]
    public function react_keys_exist_in_both_languages(): void
    {
        $keys = [];
        /** @var SplFileInfo $file */
        foreach (File::allFiles(resource_path('js')) as $file) {
            preg_match_all("/\\bt\\(\\s*'([A-Za-z0-9_.]+)'/", $file->getContents(), $m);
            foreach ($m[1] as $key) {
                $keys['web.'.$key][] = $file->getRelativePathname();
            }
        }

        $this->assertNotEmpty($keys);
        $this->assertKeysExist($keys);
    }

    #[Test]
    public function every_enum_case_is_translated(): void
    {
        $checked = 0;
        foreach (File::allFiles(app_path()) as $file) {
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (! enum_exists($class) || ! in_array(TranslatableEnum::class, (new ReflectionClass($class))->getTraitNames(), true)) {
                continue;
            }
            foreach ($class::cases() as $case) {
                $this->assertKeysExist([$class::translationKey().'.'.$case->value => [$class]]);
                $checked++;
            }
        }

        $this->assertGreaterThan(20, $checked);
    }

    #[Test]
    public function every_filament_resource_label_is_translated(): void
    {
        $checked = 0;
        foreach (File::allFiles(app_path('Filament')) as $file) {
            if (! str_ends_with($file->getFilename(), 'Resource.php') || ! str_contains($file->getRelativePath(), 'Resources')) {
                continue;
            }
            $class = 'App\\Filament\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            $reflection = new ReflectionClass($class);
            $key = $reflection->getStaticPropertyValue('translationKey');
            $this->assertKeysExist(["resources.{$key}.singular" => [$class], "resources.{$key}.plural" => [$class]]);
            if ($reflection->hasProperty('navigationGroupKey') && ($group = $reflection->getStaticPropertyValue('navigationGroupKey'))) {
                $this->assertKeysExist(["resources.groups.{$group}" => [$class]]);
            }
            $checked++;
        }

        $this->assertGreaterThanOrEqual(12, $checked);
    }

    /** @param array<string, list<string>> $keys key => files using it */
    private function assertKeysExist(array $keys): void
    {
        foreach ($keys as $key => $files) {
            foreach (['ar', 'en'] as $locale) {
                $this->assertTrue(
                    trans()->hasForLocale($key, $locale),
                    sprintf('Missing %s translation [%s], used in %s', $locale, $key, implode(', ', array_unique($files))),
                );
            }
        }
    }
}
