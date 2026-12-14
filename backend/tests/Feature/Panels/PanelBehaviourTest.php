<?php

namespace Tests\Feature\Panels;

use App\Domains\Billing\Enums\FeatureType;
use App\Domains\Billing\Models\Feature;
use App\Domains\Billing\Models\Package;
use App\Filament\Concerns\PlanResourceSchema;
use App\Models\User;
use App\Support\Filament\InitialsAvatarProvider;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Regression tests for problems found by the end-to-end browser test.
 */
class PanelBehaviourTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    /**
     * Livewire updates already run the web group. Running cookie decryption and the
     * session a second time started an empty session and signed users out.
     */
    #[Test]
    public function livewire_updates_do_not_start_the_session_twice(): void
    {
        $this->get('/admin/login');

        $persistent = Livewire::getPersistentMiddleware();

        $this->assertNotContains(StartSession::class, $persistent);
        $this->assertNotContains(EncryptCookies::class, $persistent);
        $this->assertNotContains(AddQueuedCookiesToResponse::class, $persistent);
    }

    #[Test]
    public function limit_features_show_the_limit_field(): void
    {
        $limit = Feature::query()->where('type', FeatureType::Limit->value)->firstOrFail();
        $toggle = Feature::query()->where('type', '!=', FeatureType::Limit->value)->firstOrFail();

        $this->assertTrue(PlanResourceSchema::isLimit($limit->id));
        $this->assertFalse(PlanResourceSchema::isLimit($toggle->id));
        $this->assertFalse(PlanResourceSchema::isLimit(null));
    }

    #[Test]
    #[DataProvider('locales')]
    public function package_edit_page_shows_the_seeded_limits(string $locale): void
    {
        $admin = User::factory()->platformAdmin()->create(['locale' => $locale]);
        $package = Package::query()->where('code', 'basic')->firstOrFail();

        $this->actingAs($admin)->get("/admin/packages/{$package->id}/edit")
            ->assertOk()
            ->assertSee(trans('fields.limit_value', [], $locale));
    }

    #[Test]
    #[DataProvider('locales')]
    public function subscription_form_lists_packages_by_name(string $locale): void
    {
        $admin = User::factory()->platformAdmin()->create(['locale' => $locale]);
        $package = Package::query()->where('code', 'basic')->firstOrFail();

        $this->actingAs($admin)->get('/admin/subscriptions/create')
            ->assertOk()
            ->assertSee($package->getTranslation('name', $locale));
    }

    #[Test]
    public function panels_load_no_font_or_avatar_from_other_sites(): void
    {
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)->get('/admin')
            ->assertOk()
            ->assertDontSee('fonts.bunny.net')
            ->assertDontSee('ui-avatars.com')
            ->assertSee('/build/assets/fonts-', false);
    }

    #[Test]
    public function avatars_are_inline_initials(): void
    {
        $user = User::factory()->create(['name' => 'Ali Saleh']);

        $url = app(InitialsAvatarProvider::class)->get($user);

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $url);
        $this->assertStringContainsString('>AS<', base64_decode(substr($url, strlen('data:image/svg+xml;base64,'))));
    }
}
