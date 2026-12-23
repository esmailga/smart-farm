<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** A new password by email, for people who forgot theirs. */
class PasswordResetController extends Controller
{
    public function request(): Response
    {
        return Inertia::render('Auth/ForgotPassword', ['sent' => session('password_link_sent') === true]);
    }

    /** The answer is the same whether or not the email has an account, so nobody can find out who has one. */
    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
        // Someone the platform blocked gets no link: a new password would not let them in.
        Password::sendResetLink(['email' => $data['email'], 'is_active' => true]);

        return redirect()->route('password.request')->with('password_link_sent', true);
    }

    public function edit(Request $request, string $token): Response
    {
        return Inertia::render('Auth/ResetPassword', ['token' => $token, 'email' => (string) $request->query('email')]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ]);

        $status = Password::reset([...$data, 'is_active' => true], function (User $user, string $password): void {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            // Whoever knew the old password is signed out on every device.
            if (config('session.driver') === 'database') {
                DB::table((string) config('session.table'))->where('user_id', $user->getKey())->delete();
            }
            activity('auth')->causedBy($user)->performedOn($user)->event('password_reset')->log('password_reset');
        });
        if ($status !== Password::PASSWORD_RESET) {
            // An unknown email gets the answer of a used or old link, for the same reason as above.
            throw ValidationException::withMessages(['email' => __('web.auth.link_expired')]);
        }

        return redirect()->route('login')->with('password_changed', true);
    }
}
