<?php

namespace Tests\Feature\Web;

use App\Domains\Access\Models\Passkey;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakePhone;
use Tests\TestCase;

/** Managing passkeys on the account page and signing in with Face ID or a fingerprint. */
class PasskeyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['passkeys.relying_party_id' => 'localhost', 'passkeys.allowed_origins' => ['http://localhost:8000']]);
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->create(['email' => 'farmer@example.test', ...$attributes]);
    }

    private function signInWithPassword(): TestResponse
    {
        return $this->post('/login', ['email' => 'farmer@example.test', 'password' => 'password']);
    }

    private function save(FakePhone $phone): TestResponse
    {
        $options = $this->getJson('/user/passkeys/options')->assertOk()->json('options');

        return $this->postJson('/user/passkeys', ['name' => 'iPhone', 'credential' => $phone->save($options)]);
    }

    private function signInWith(FakePhone $phone, string $query = '', bool $verified = true): TestResponse
    {
        $options = $this->getJson('/passkeys/login/options')->assertOk()->json('options');

        return $this->postJson('/passkeys/login'.$query, ['credential' => $phone->signIn($options, $verified), 'remember' => false]);
    }

    private function signOut(): void
    {
        $this->post('/logout');
        $this->assertGuest();
    }

    /** A person with a saved phone, signed out again. */
    private function savedPhone(): FakePhone
    {
        $this->signInWithPassword();
        $this->save($phone = new FakePhone)->assertOk();
        $this->signOut();

        return $phone;
    }

    #[Test]
    public function a_password_sign_in_goes_straight_to_the_intended_page_without_an_offer_page(): void
    {
        $user = $this->user();
        $this->get('/farms')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Login')
            ->has('csrf_token')
            ->where('old.email', '')
            ->where('old.remember', false));

        $this->signInWithPassword()->assertRedirect(url('/farms'));
        $this->get('/passkeys/offer')->assertNotFound();

        $this->save(new FakePhone)->assertOk();
        $this->assertSame('iPhone', $user->passkeys()->sole()->name);
        $this->assertTrue(Activity::query()->where('event', 'passkey_saved')->where('causer_id', $user->id)->exists());
    }

    #[Test]
    public function a_saved_phone_signs_in_without_the_password(): void
    {
        $user = $this->user();
        $phone = $this->savedPhone();

        $this->signInWith($phone)->assertOk()->assertJson(['redirect' => route('dashboard')]);

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->passkeys()->sole()->last_used_at);
        $this->assertSame('passkey', Activity::query()->where('event', 'login')->latest('id')->first()->properties['method']);
    }

    #[Test]
    public function face_id_must_be_checked_to_sign_in_and_to_save(): void
    {
        $this->user();
        $phone = $this->savedPhone();
        $this->signInWith($phone, verified: false)->assertUnprocessable();
        $this->assertGuest();

        $this->signInWithPassword();
        $options = $this->getJson('/user/passkeys/options')->json('options');
        $this->postJson('/user/passkeys', ['name' => 'iPhone', 'credential' => (new FakePhone)->save($options, verified: false)])->assertUnprocessable();
    }

    #[Test]
    public function an_answer_made_for_another_site_or_used_twice_is_refused(): void
    {
        $this->user();
        $this->signInWithPassword();
        $this->save(new FakePhone('https://evil.example'))->assertUnprocessable();
        $this->save($phone = new FakePhone)->assertOk();
        $this->signOut();

        $options = $this->getJson('/passkeys/login/options')->json('options');
        $credential = $phone->signIn($options);
        $this->postJson('/passkeys/login', ['credential' => $credential])->assertOk();
        $this->signOut();
        $this->getJson('/passkeys/login/options');
        $this->postJson('/passkeys/login', ['credential' => $credential])->assertUnprocessable();
        $this->assertGuest();
    }

    #[Test]
    public function removed_disabled_and_deleted_accounts_cannot_use_their_saved_phone(): void
    {
        $user = $this->user();
        $phone = $this->savedPhone();

        $user->forceFill(['is_active' => false])->save();
        $this->signInWith($phone)->assertUnprocessable();
        $user->forceFill(['is_active' => true])->save();
        $user->delete();
        $this->signInWith($phone)->assertUnprocessable();
        $user->restore();
        $this->signInWith($phone)->assertOk();
        $this->signOut();

        $user->passkeys()->delete();
        $this->signInWith($phone)->assertUnprocessable();
        $this->assertGuest();
    }

    #[Test]
    #[DataProvider('locales')]
    public function saved_phones_are_listed_and_can_be_removed(string $locale): void
    {
        $user = $this->user(['locale' => $locale]);
        $this->signInWithPassword();
        $this->save(new FakePhone)->assertOk();
        $passkey = $user->passkeys()->sole();

        $this->get('/account/passkeys')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Account/Passkeys')
            ->has('passkeys', 1)
            ->where('passkeys.0.name', 'iPhone')
            ->missing('passkeys.0.credential')
            ->where('translations.passkeys.title', trans('web.passkeys.title', [], $locale)));

        $this->deleteJson('/user/passkeys/'.$passkey->id)->assertOk();
        $this->assertSame(0, Passkey::query()->count());
        $this->assertTrue(Activity::query()->where('event', 'passkey_removed')->where('causer_id', $user->id)->exists());
    }

    #[Test]
    public function nobody_can_remove_someone_elses_phone(): void
    {
        $this->user();
        $this->savedPhone();
        $passkey = Passkey::query()->sole();
        User::factory()->create(['email' => 'worker@example.test']);
        $this->post('/login', ['email' => 'worker@example.test', 'password' => 'password']);

        $this->deleteJson('/user/passkeys/'.$passkey->id)->assertForbidden();
        $this->deleteJson('/user/passkeys/not-an-id')->assertNotFound();
        $this->assertModelExists($passkey);
    }

    #[Test]
    public function changing_saved_phones_asks_for_the_password_again_after_a_while(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $this->getJson('/user/passkeys/options')->assertStatus(423);
        $this->get('/account/passkeys')->assertRedirect('/confirm-password');
        $this->get('/confirm-password')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/ConfirmPassword')->where('has_passkey', false));

        $this->post('/confirm-password', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->post('/confirm-password', ['password' => 'password'])->assertRedirect('/account/passkeys');
        $this->getJson('/user/passkeys/options')->assertOk();
    }

    /** @return array<string, array{string}> */
    public static function panels(): array
    {
        return ['admin' => ['admin'], 'org' => ['org'], 'doctor' => ['doctor'], 'engineer' => ['engineer']];
    }

    #[Test]
    #[DataProvider('panels')]
    public function every_panels_sign_in_page_has_the_button(string $panel): void
    {
        foreach (['ar', 'en'] as $locale) {
            $this->get("/{$panel}/login?lang={$locale}")->assertOk()
                ->assertSee('/passkeys/login?panel='.$panel, false)
                ->assertSee(trans('web.passkeys.sign_in', [], $locale));
        }
    }

    #[Test]
    public function a_panels_password_sign_in_opens_the_panel_directly(): void
    {
        $admin = $this->user();
        $admin->forceFill(['is_platform_admin' => true])->save();
        Filament::setCurrentPanel('admin');

        Livewire::test(Login::class)->fillForm(['email' => 'farmer@example.test', 'password' => 'password'])
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect(url('/admin'));
        $this->get('/account/passkeys')->assertOk();
    }

    #[Test]
    public function signing_in_on_a_panels_page_opens_that_panel_only_for_those_who_may(): void
    {
        $user = $this->user();
        $phone = $this->savedPhone();
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->signInWith($phone, '?panel=admin')->assertJson(['redirect' => route('dashboard')]);
        $this->signOut();

        $user->forceFill(['is_platform_admin' => true])->save();
        $this->signInWith($phone, '?panel=admin')->assertJson(['redirect' => url('/admin')]);
        $this->signOut();
        $this->signInWith($phone, '?panel=nonsense')->assertJson(['redirect' => route('dashboard')]);
    }
}
