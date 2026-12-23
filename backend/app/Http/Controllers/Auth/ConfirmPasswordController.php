<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Asks a signed-in person for their password again before their saved phones can be changed. */
class ConfirmPasswordController extends Controller
{
    public function create(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Auth/ConfirmPassword', ['has_passkey' => $user->hasPasskeysEnabled()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string', 'current_password:web']]);
        $request->session()->passwordConfirmed();

        return redirect()->intended(route('passkeys.index'));
    }
}
