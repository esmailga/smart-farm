<?php

namespace Tests\Feature\Web;

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LocalizationHttpTest extends TestCase
{
    #[Test]
    public function arabic_is_the_default_language(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('<html lang="ar" dir="rtl">', false)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Login')
                ->where('locale', 'ar')
                ->where('dir', 'rtl')
                ->where('translations.auth.submit', 'تسجيل الدخول'));
    }

    #[Test]
    #[DataProvider('locales')]
    public function language_can_be_chosen_and_is_remembered(string $locale): void
    {
        $dir = $locale === 'ar' ? 'rtl' : 'ltr';

        $this->get('/login?lang='.$locale)->assertSee("<html lang=\"{$locale}\" dir=\"{$dir}\">", false);

        // Remembered in the session for the next request without ?lang.
        $this->get('/login')
            ->assertSee("<html lang=\"{$locale}\" dir=\"{$dir}\">", false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('locale', $locale)
                ->where('translations.auth.submit', trans('web.auth.submit', [], $locale)));
    }

    #[Test]
    public function an_english_browser_still_gets_arabic_by_default(): void
    {
        $this->withHeader('Accept-Language', 'en-US,en;q=0.9')
            ->get('/login')
            ->assertSee('<html lang="ar" dir="rtl">', false);
    }

    #[Test]
    public function unsupported_language_falls_back_to_arabic(): void
    {
        $this->get('/login?lang=fr')->assertSee('<html lang="ar" dir="rtl">', false);
    }

    #[Test]
    public function signed_in_users_language_is_saved_on_their_profile(): void
    {
        $user = User::factory()->create(['locale' => 'ar']);

        $this->actingAs($user)->get('/dashboard?lang=en')->assertOk();

        $this->assertSame('en', $user->fresh()->locale);
        $this->flushSession();
        $this->actingAs($user->fresh())->get('/dashboard')->assertSee('<html lang="en" dir="ltr">', false);
    }

    #[Test]
    #[DataProvider('locales')]
    public function validation_errors_are_translated(string $locale): void
    {
        $this->get('/login?lang='.$locale);

        $response = $this->from('/login')->post('/login', ['email' => '', 'password' => '']);

        $response->assertSessionHasErrors(['email', 'password']);
        $message = session('errors')->first('email');
        $expected = $locale === 'ar' ? 'حقل البريد الإلكتروني مطلوب.' : 'The email field is required.';
        $this->assertSame($expected, $message);
    }

    #[Test]
    #[DataProvider('locales')]
    public function failed_login_message_is_translated(string $locale): void
    {
        User::factory()->create(['email' => 'someone@example.test']);
        $this->get('/login?lang='.$locale);

        $this->from('/login')->post('/login', ['email' => 'someone@example.test', 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['email' => trans('auth.failed', [], $locale)]);
    }

    #[Test]
    #[DataProvider('locales')]
    public function dashboard_renders_in_both_languages(string $locale): void
    {
        $user = User::factory()->create(['locale' => $locale, 'name' => 'Ali']);

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('locale', $locale)
                ->has('organizations', 0)
                ->where('translations.dashboard.welcome', trans('web.dashboard.welcome', [], $locale)));
    }

    #[Test]
    public function users_can_sign_in_and_out(): void
    {
        $user = User::factory()->create(['email' => 'farmer@example.test']);

        $this->post('/login', ['email' => 'farmer@example.test', 'password' => 'password'])
            ->assertRedirect('/passkeys/offer');
        $this->assertAuthenticatedAs($user);

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    #[Test]
    public function inactive_users_cannot_sign_in(): void
    {
        $user = User::factory()->create(['email' => 'old@example.test']);
        $user->forceFill(['is_active' => false])->save();

        $this->post('/login', ['email' => 'old@example.test', 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    #[Test]
    #[DataProvider('locales')]
    public function language_picked_on_the_sign_in_page_is_kept_after_signing_in(string $locale): void
    {
        $other = $locale === 'ar' ? 'en' : 'ar';
        $user = User::factory()->create(['email' => 'picker@example.test', 'locale' => $other]);

        $this->get("/login?lang={$locale}")->assertOk();
        $this->post('/login', ['email' => 'picker@example.test', 'password' => 'password'])
            ->assertRedirect('/passkeys/offer');

        $this->assertSame($locale, $user->fresh()->locale);
        $this->get('/dashboard')->assertSee('lang="'.$locale.'"', false);
    }

    #[Test]
    public function saved_language_is_used_when_none_is_picked_on_the_sign_in_page(): void
    {
        $user = User::factory()->create(['email' => 'saved@example.test', 'locale' => 'en']);

        $this->post('/login', ['email' => 'saved@example.test', 'password' => 'password']);

        $this->assertSame('en', $user->fresh()->locale);
    }

    #[Test]
    public function error_pages_follow_the_persons_language(): void
    {
        $user = User::factory()->create(['locale' => 'en']);
        $this->actingAs($user)->get('/no/such/page')->assertNotFound()->assertSee(trans('errors.404.title', [], 'en'));
        $user->forceFill(['locale' => 'ar'])->save();
        $this->actingAs($user->fresh())->get('/no/such/page')->assertNotFound()
            ->assertSee(trans('errors.404.title', [], 'ar'))->assertSee('dir="rtl"', false)->assertDontSee('Not Found');
    }
}
