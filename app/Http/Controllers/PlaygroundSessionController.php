<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\TwoFactorAuthentication;
use App\Http\Requests\PlaygroundLoginRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class PlaygroundSessionController extends Controller
{
    public function create(): View
    {
        return view('playground-login');
    }

    public function store(PlaygroundLoginRequest $request, TwoFactorAuthentication $twoFactor): RedirectResponse
    {
        $guard = Auth::guard('web');
        $request->session()->forget('two_factor');
        if (! $guard->validate($request->validated())) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        $user = $guard->getLastAttempted();
        $request->session()->regenerate(true);
        if ($user->twoFactorEnabled()) {
            $twoFactor->challenge($user);

            return to_route('two-factor.challenge');
        }

        $guard->login($user);
        $request->session()->put('two_factor.proof', $user->twoFactorProof());
        if ($user->requiresTwoFactor()) {
            return to_route('two-factor.settings');
        }

        return redirect()->intended(route('playground.index'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('login');
    }
}
