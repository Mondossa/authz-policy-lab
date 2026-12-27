<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\TwoFactorAuthentication;
use App\Http\Requests\TwoFactorRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class TwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactorAuthentication $twoFactor) {}

    public function challenge(): Response|RedirectResponse
    {
        return $this->twoFactor->awaitingLogin() ? $this->page(['challenge' => true]) : to_route('login');
    }

    public function verify(TwoFactorRequest $request): RedirectResponse
    {
        if (! $this->twoFactor->awaitingLogin()) {
            return to_route('login');
        }

        $user = $this->twoFactor->verifyLogin($request->validated('code'));
        Auth::guard('web')->login($user);
        $request->session()->regenerate(true);

        if ($this->twoFactor->recentlyRecovered()) {
            return to_route('two-factor.settings');
        }

        return redirect()->intended(route('playground.index'));
    }

    public function finish(Request $request): RedirectResponse
    {
        abort_unless($request->user('web')->twoFactorEnabled(), 403);

        return redirect()->intended(route('playground.index'));
    }

    public function settings(Request $request): Response
    {
        $user = $request->user('web');

        return $this->page([
            'required' => $user->requiresTwoFactor(),
            'enabled' => $user->twoFactorEnabled(),
            'remaining' => count($user->two_factor_recovery_hashes ?? []),
            'pairing' => $this->twoFactor->pairing($user),
            'recovered' => $this->twoFactor->recentlyRecovered(),
        ]);
    }

    public function begin(TwoFactorRequest $request): RedirectResponse
    {
        $this->twoFactor->begin($request->user('web'), $request->validated('code'));

        return to_route('two-factor.settings');
    }

    public function confirm(TwoFactorRequest $request): Response
    {
        return $this->page(['codes' => $this->twoFactor->change($request->user('web'), 'confirm', $request->validated('code'))]);
    }

    public function regenerate(TwoFactorRequest $request): Response
    {
        return $this->page(['codes' => $this->twoFactor->change($request->user('web'), 'regenerate', $request->validated('code'))]);
    }

    public function disable(TwoFactorRequest $request): RedirectResponse
    {
        $this->twoFactor->change($request->user('web'), 'disable', $request->validated('code'));

        return to_route('two-factor.settings')->with('status', 'Two-factor authentication disabled.');
    }

    /** @param array<string,mixed> $data */
    private function page(array $data): Response
    {
        return response()->view('two-factor', $data)
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Frame-Options', 'DENY');
    }
}
