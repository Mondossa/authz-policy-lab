<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\SecurityDashboard;
use App\Models\Organization;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class SecurityDashboardController extends Controller
{
    public function __invoke(Organization $organization, SecurityDashboard $dashboard): Response
    {
        Gate::authorize('viewSecurity', $organization);

        return response()->view('playground-security', compact('organization') + $dashboard->handle($organization))
            ->header('Cache-Control', 'private, no-store');
    }
}
