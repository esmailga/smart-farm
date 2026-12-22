<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\TestCase;
use PHPUnit\Framework\Attributes\Test;

// Checks static files only, so it skips the database the shared TestCase sets up.
class CropArtworkTest extends TestCase
{
    private const LAUNCH_CROPS = [
        'mango', 'banana', 'date_palm', 'grape', 'pomegranate', 'coffee', 'qat',
        'orange', 'tangerine',
        'tomato', 'potato', 'onion', 'cucumber', 'sweet_pepper', 'zucchini', 'chili', 'carrot', 'eggplant',
    ];

    #[Test]
    public function every_launch_crop_and_the_default_has_artwork(): void
    {
        foreach ([...self::LAUNCH_CROPS, 'default'] as $code) {
            $this->assertFileExists(public_path("images/crops/{$code}.svg"));
        }
    }

    #[Test]
    public function the_frontend_list_matches_the_artwork_files(): void
    {
        preg_match('/CROP_ARTWORK = \[(.*?)\]/s', file_get_contents(resource_path('js/lib/crops.ts')), $match);
        preg_match_all("/'([a-z_]+)'/", $match[1], $codes);

        $files = array_map(fn ($path) => basename($path, '.svg'), glob(public_path('images/crops/*.svg')));

        $this->assertSame(self::LAUNCH_CROPS, $codes[1]);
        $this->assertEqualsCanonicalizing([...self::LAUNCH_CROPS, 'default'], $files);
    }

    #[Test]
    public function artwork_is_small_self_contained_and_valid_svg(): void
    {
        foreach (glob(public_path('images/crops/*.svg')) as $path) {
            $svg = file_get_contents($path);
            $name = basename($path);

            $this->assertLessThan(4096, strlen($svg), "{$name} should stay under 4 kB");
            $this->assertNotFalse(simplexml_load_string($svg), "{$name} should be valid XML");
            $this->assertStringContainsString('viewBox="0 0 64 64"', $svg, $name);
            $this->assertDoesNotMatchRegularExpression('/<script|<image|<foreignObject|\bon[a-z]+=|href="(?!#)/i', $svg, "{$name} should not load or run anything");
        }
    }
}
