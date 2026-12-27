<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ApplicationClient;
use App\Tenancy\OrganizationContext;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class ResolveApplicationOrganization
{
    public function __construct(private readonly OrganizationContext $context) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $client = $request->user();
        abort_unless($client instanceof ApplicationClient
            && $client->currentAccessToken() instanceof PersonalAccessToken
            && $client->tokenCan(ApplicationClient::AUTHORIZE_ABILITY), 403);

        // The authenticated client establishes the tenant before route binding can load a resource.
        $organizationId = (int) $client->organization_id;
        abort_unless((string) $organizationId === $request->route('organization'), 404);

        return $this->context->run($organizationId, fn (): Response => $next($request));
    }
}
