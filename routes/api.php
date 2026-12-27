<?php

declare(strict_types=1);

use App\Http\Controllers\ApplicationAuthorizationController;
use App\Http\Controllers\AuditExportController;
use App\Http\Controllers\CatalogMutationController;
use App\Http\Controllers\EvaluatePolicyController;
use App\Http\Controllers\ListResourcePoliciesController;
use App\Http\Controllers\ResourceController;
use App\Http\Controllers\ShowOrganizationController;
use App\Http\Middleware\ResolveApplicationOrganization;
use App\Http\Middleware\ResolveOrganization;
use Illuminate\Support\Facades\Route;

Route::post('/v1/organizations/{organization}/resources/{resource}/authorize', ApplicationAuthorizationController::class)
    ->whereNumber(['organization', 'resource'])
    ->middleware(['auth:sanctum', ResolveApplicationOrganization::class])
    ->scopeBindings()
    ->name('api.v1.organizations.resources.authorize');

Route::prefix('/v1/organizations/{organization}')
    ->where([
        'organization' => '[0-9]+',
        'resource' => '[0-9]+',
        'resourceId' => '[0-9]+',
        'policyId' => '[0-9]+',
        'exportId' => '[0-9]+',
    ])
    ->middleware(['auth:sanctum', ResolveOrganization::class])
    ->scopeBindings()
    ->name('api.v1.organizations.')
    ->group(function (): void {
        Route::get('/', ShowOrganizationController::class)->can('view', 'organization')->name('show');
        Route::get('/resources', [ResourceController::class, 'index'])->name('resources.index');
        Route::get('/resources/{resource}', [ResourceController::class, 'show'])->name('resources.show');
        Route::get('/resources/{resource}/policies', ListResourcePoliciesController::class)->name('resources.policies.index');
        Route::post('/resources/{resource}/evaluate', EvaluatePolicyController::class)->name('resources.evaluate');
        Route::post('/resources', CatalogMutationController::class)->name('resources.store');
        Route::put('/resources/{resourceId}', CatalogMutationController::class)->name('resources.update');
        Route::delete('/resources/{resourceId}', CatalogMutationController::class)->name('resources.destroy');
        Route::post('/resources/{resourceId}/policies', CatalogMutationController::class)->name('policies.store');
        Route::put('/resources/{resourceId}/policies/{policyId}', CatalogMutationController::class)->name('policies.update');
        Route::delete('/resources/{resourceId}/policies/{policyId}', CatalogMutationController::class)->name('policies.destroy');
        Route::post('/audit-exports', [AuditExportController::class, 'store'])->name('audit-exports.store');
        Route::get('/audit-exports/{exportId}', [AuditExportController::class, 'show'])->name('audit-exports.show');
    });
