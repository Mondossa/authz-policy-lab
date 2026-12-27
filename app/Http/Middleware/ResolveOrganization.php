<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Membership;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveOrganization
{
    public function __construct(private OrganizationContext $context) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        if ($request->routeIs('api.*') && ! $user->twoFactorEnabled() && $user->requiresTwoFactor()) {
            abort(403, 'Complete two-factor setup in the dashboard before using personal API tokens.');
        }

        $routeOrganization = $request->route('organization');
        $organizationId = is_string($routeOrganization)
            ? filter_var($routeOrganization, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        abort_unless(is_int($organizationId), 404);

        return $this->context->run($organizationId, static function () use ($user, $request, $next): Response {
            abort_unless(Membership::query()->whereBelongsTo($user)->exists(), 404);

            return $next($request);
        });
    }
}
