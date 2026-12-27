<?php

declare(strict_types=1);

namespace App\Providers;

use App\Tenancy\OrganizationContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(OrganizationContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('two-factor', static function (Request $request): array {
            $id = $request->user('web')?->id ?? $request->session()->get('two_factor.login.id');

            return [
                Limit::perMinute(6)->by('account:'.$id),
                Limit::perMinute(30)->by('ip:'.$request->ip()),
            ];
        });
    }
}
