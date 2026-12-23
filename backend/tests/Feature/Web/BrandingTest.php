<?php

namespace Tests\Feature\Web;

use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    #[Test]
    #[DataProvider('panels')]
    public function every_panel_has_the_shared_sign_in_screen(string $panel, string $locale): void
    {
        $this->get("/{$panel}/login?lang={$locale}")
            ->assertOk()
            ->assertSee("/brand/logo-{$locale}-white.svg", false)
            ->assertSee(trans('web.auth.headline', [], $locale))
            ->assertSee(trans('web.auth.forgot', [], $locale))
            ->assertSee('lang='.($locale === 'ar' ? 'en' : 'ar'), false)
            ->assertSee('data-passkey-sign-in', false);
    }

    /** @return iterable<string, array{string, string}> */
    public static function panels(): iterable
    {
        foreach (['admin', 'org', 'doctor', 'engineer'] as $panel) {
            foreach (['ar', 'en'] as $locale) {
                yield "{$panel} {$locale}" => [$panel, $locale];
            }
        }
    }

    #[Test]
    public function panels_show_the_logo_with_their_own_name(): void
    {
        $this->actingAs(User::factory()->platformAdmin()->create())->get('/admin')
            ->assertOk()
            ->assertSee('/brand/mark.svg', false)
            ->assertSee(__('app.admin_panel'))
            ->assertSee('/favicon.svg', false);
    }

    #[Test]
    public function every_logo_file_a_page_asks_for_exists(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $this->assertFileExists(public_path("brand/logo-{$locale}.svg"));
            $this->assertFileExists(public_path("brand/logo-{$locale}-white.svg"));
        }
        foreach (['brand/mark.svg', 'brand/mark-white.svg', 'brand/mosaic.svg', 'favicon.svg', 'favicon.ico', 'apple-touch-icon.png'] as $file) {
            $this->assertFileExists(public_path($file));
            $this->assertGreaterThan(0, filesize(public_path($file)));
        }
    }
}
