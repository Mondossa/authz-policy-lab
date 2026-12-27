<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        if (! $user || $request->routeIs('logout')) {
            return $next($request);
        }

        if ($user->two_factor_version !== null && $request->session()->get('two_factor.proof') !== $user->twoFactorProof()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return to_route('login');
        }

        if (! $request->routeIs('two-factor.*') && ! $user->twoFactorEnabled() && $user->requiresTwoFactor()) {
            return redirect()->guest(route('two-factor.settings'));
        }

        return $next($request);
    }
}
