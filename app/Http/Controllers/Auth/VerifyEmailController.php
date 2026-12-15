<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class VerifyEmailController extends Controller
{
    /**
     * Mark the email address of the user the signed link was issued for as verified.
     *
     * The `signed` middleware proves the link is genuine, so this does not depend on who
     * (if anyone) is logged in: opening it in a browser signed in as another account used
     * to fail with "This action is unauthorized".
     */
    public function __invoke(Request $request, string $id, string $hash): RedirectResponse
    {
        $user = User::find($id);

        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            abort(403, 'This verification link is invalid.');
        }

        if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        // Signed in as this user: carry on into the app.
        if ($request->user()?->is($user)) {
            return redirect()->intended(route('dashboard', absolute: false).'?verified=1');
        }

        $message = "{$user->email} has been verified.";

        // Signed in as another account: leave that session alone and say so.
        if ($request->user()) {
            return redirect()->route('dashboard')
                ->with('success', $message.' Log out and sign in with that address to use it.');
        }

        // Guest: the address is verified, now sign in with it.
        return redirect()->route('login')
            ->with('status', $message.' Please log in to continue.');
    }
}
