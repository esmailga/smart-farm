<?php

namespace Tests\Feature\Web;

use App\Domains\Access\Notifications\ResetPassword;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** A new password by email, for people who forgot theirs. */
class PasswordResetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
    }

    #[Test]
    #[DataProvider('locales')]
    public function a_forgotten_password_is_replaced_through_a_link_in_the_persons_language(string $locale): void
    {
        $user = User::factory()->create(['locale' => $locale, 'password' => 'old-password']);
        $oldToken = $user->remember_token;
        DB::table('sessions')->insert(['id' => 'other-phone', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);

        $this->post('/forgot-password', ['email' => $user->email])->assertRedirect('/forgot-password');

        $link = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $sent) use ($user, $locale, &$link): bool {
            app()->setLocale($user->preferredLocale());
            $mail = $sent->toMail($user);
            $link = $mail->actionUrl;

            return $mail->subject === trans('notifications.reset_password.title', [], $locale);
        });
        $this->get($link)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('Auth/ResetPassword')->where('email', $user->email)->where('locale', $locale));

        $token = basename((string) parse_url($link, PHP_URL_PATH));
        $data = ['token' => $token, 'email' => $user->email, 'password' => 'new-password', 'password_confirmation' => 'new-password'];
        config(['session.driver' => 'database']);
        $this->post('/reset-password', $data)->assertRedirect('/login');
        config(['session.driver' => 'array']);
        $user->refresh();
        $this->assertTrue(Hash::check('new-password', $user->password));
        $this->assertNotSame($oldToken, $user->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-phone']);
        $this->assertFalse(Auth::check(), 'they sign in with the new password');

        // The link works once.
        $this->post('/reset-password', [...$data, 'password' => 'third-password', 'password_confirmation' => 'third-password'])->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    #[Test]
    public function the_answer_does_not_tell_who_has_an_account(): void
    {
        $blocked = User::factory()->create(['is_active' => false]);

        foreach ([User::factory()->create()->email, 'nobody@example.test', $blocked->email] as $email) {
            $this->post('/forgot-password', ['email' => $email])->assertRedirect('/forgot-password')->assertSessionHasNoErrors()->assertSessionHas('password_link_sent', true);
        }
        Notification::assertNotSentTo($blocked, ResetPassword::class);
        Notification::assertCount(1);

        $data = ['token' => 'wrong', 'password' => 'new-password', 'password_confirmation' => 'new-password'];
        foreach (['nobody@example.test', User::factory()->create()->email] as $email) {
            $this->post('/reset-password', [...$data, 'email' => $email])->assertSessionHasErrors(['email' => __('web.auth.link_expired')]);
        }
    }

    #[Test]
    public function someone_blocked_cannot_use_a_link_they_already_had(): void
    {
        $user = User::factory()->create();
        $token = Password::createToken($user);
        $user->forceFill(['is_active' => false])->save();

        $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'new-password', 'password_confirmation' => 'new-password'])
            ->assertSessionHasErrors('email');
        $this->assertFalse(Hash::check('new-password', $user->refresh()->password));
    }

    #[Test]
    public function a_new_password_is_long_enough_and_typed_twice(): void
    {
        $user = User::factory()->create();
        $data = ['token' => Password::createToken($user), 'email' => $user->email];

        $this->post('/reset-password', [...$data, 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post('/reset-password', [...$data, 'password' => 'new-password', 'password_confirmation' => 'other-password'])->assertSessionHasErrors('password');
    }
}
