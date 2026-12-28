<?php

use App\Http\Controllers\AccessReviewController;
use App\Http\Controllers\AuditExportController;
use App\Http\Controllers\DutyRuleController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PermissionMatrixController;
use App\Http\Controllers\PlaygroundAccessRequestController;
use App\Http\Controllers\PlaygroundAuditController;
use App\Http\Controllers\PlaygroundCatalogController;
use App\Http\Controllers\PlaygroundController;
use App\Http\Controllers\PlaygroundMembershipController;
use App\Http\Controllers\PlaygroundPolicyController;
use App\Http\Controllers\PlaygroundSessionController;
use App\Http\Controllers\PolicyHistoryController;
use App\Http\Controllers\SecurityDashboardController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Middleware\ResolveOrganization;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware(['signed', 'throttle:20,1'])->prefix('invitations/{organizationId}/{invitationId}')
    ->where(['organizationId' => '[1-9][0-9]*', 'invitationId' => '[1-9][0-9]*'])
    ->group(function (): void {
        Route::get('/', [InvitationController::class, 'show'])->name('invitations.show');
        Route::post('/', [InvitationController::class, 'accept'])->name('invitations.accept');
    });

Route::middleware('guest:web')->group(function (): void {
    Route::get('/two-factor/challenge', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
    Route::post('/two-factor/challenge', [TwoFactorController::class, 'verify'])->middleware('throttle:two-factor')->name('two-factor.verify');
    Route::get('/login', [PlaygroundSessionController::class, 'create'])->name('login');
    Route::post('/login', [PlaygroundSessionController::class, 'store'])->middleware('throttle:6,1')->name('login.store');
});

Route::middleware('auth:web')->group(function (): void {
    Route::get('/security/continue', [TwoFactorController::class, 'finish'])->name('two-factor.continue');
    Route::get('/security', [TwoFactorController::class, 'settings'])->name('two-factor.settings');
    Route::middleware('throttle:two-factor')->prefix('security')->name('two-factor.')->group(function (): void {
        Route::post('/setup', [TwoFactorController::class, 'begin'])->name('begin');
        Route::post('/confirm', [TwoFactorController::class, 'confirm'])->name('confirm');
        Route::post('/recovery-codes', [TwoFactorController::class, 'regenerate'])->name('regenerate');
        Route::delete('/authenticator', [TwoFactorController::class, 'disable'])->name('disable');
    });
    Route::post('/logout', [PlaygroundSessionController::class, 'destroy'])->name('logout');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/summary', [NotificationController::class, 'summary'])->name('notifications.summary');
    Route::get('/notifications/live', [NotificationController::class, 'live'])->middleware('throttle:45,1,notifications')->name('notifications.live');
    Route::post('/notifications/{item}/read', [NotificationController::class, 'read'])->whereNumber('item')->name('notifications.read');
    Route::get('/playground', [PlaygroundController::class, 'index'])->name('playground.index');

    Route::prefix('/playground/organizations/{organization}')
        ->where(['organization' => '[0-9]+', 'resource' => '[0-9]+', 'resourceId' => '[0-9]+', 'policy' => '[0-9]+', 'policyId' => '[0-9]+', 'exportId' => '[0-9]+', 'membershipId' => '[0-9]+'])
        ->middleware(ResolveOrganization::class)
        ->scopeBindings()
        ->name('playground.')
        ->group(function (): void {
            Route::get('/', [PlaygroundController::class, 'organization'])->name('organization');
            foreach (['teams' => 'teams', 'roles' => 'custom-roles'] as $name => $path) {
                Route::controller(TeamController::class)->prefix($path)->name($name.'.')->group(function (): void {
                    Route::get('/', 'index')->name('index');
                    Route::get('/{team}', 'index')->whereNumber('team')->name('show');
                    Route::post('/', 'mutate')->name('store');
                    Route::delete('/{team}', 'mutate')->whereNumber('team')->name('destroy');
                    Route::post('/{team}/members', 'mutate')->whereNumber('team')->name('join');
                    Route::delete('/{team}/members/{entry}', 'mutate')->whereNumber(['team', 'entry'])->name('leave');
                    Route::post('/{team}/grants', 'mutate')->whereNumber('team')->name('grant');
                    Route::delete('/{team}/grants/{entry}', 'mutate')->whereNumber(['team', 'entry'])->name('revoke');
                });
            }
            Route::controller(DutyRuleController::class)->prefix('duties')->name('duties.')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::post('/preview', 'preview')->name('preview');
                Route::post('/', 'mutate')->name('store');
                Route::delete('/{rule}', 'mutate')->whereNumber('rule')->name('destroy');
            });
            Route::controller(AccessReviewController::class)->prefix('reviews')->name('reviews.')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'mutate')->name('store');
                Route::get('/{campaign}', 'show')->whereNumber('campaign')->name('show');
                Route::get('/{campaign}/report', 'report')->whereNumber('campaign')->name('report');
                Route::get('/{campaign}/items/{item}', 'preview')->whereNumber(['campaign', 'item'])->name('preview');
                Route::post('/{campaign}/items/{item}', 'mutate')->whereNumber(['campaign', 'item'])->name('decide');
            });
            Route::get('/security', SecurityDashboardController::class)->middleware('throttle:20,1')->name('security');
            Route::get('/permissions', PermissionMatrixController::class)->name('permissions.index');
            Route::get('/access-requests', [PlaygroundAccessRequestController::class, 'index'])->name('access.index');
            Route::post('/resources/{resourceId}/access-requests', [PlaygroundAccessRequestController::class, 'mutate'])->name('access.store');
            Route::post('/access-requests/{requestId}/approve', [PlaygroundAccessRequestController::class, 'mutate'])->whereNumber('requestId')->name('access.approve');
            Route::post('/access-requests/{requestId}/reject', [PlaygroundAccessRequestController::class, 'mutate'])->whereNumber('requestId')->name('access.reject');
            Route::get('/manage/members', [PlaygroundMembershipController::class, 'index'])->name('memberships.index');
            Route::post('/manage/invitations', [PlaygroundMembershipController::class, 'mutate'])->middleware('throttle:20,1')->name('memberships.invite');
            Route::delete('/manage/invitations/{invitationId}', [PlaygroundMembershipController::class, 'mutate'])->whereNumber('invitationId')->name('memberships.revokeInvitation');
            Route::post('/manage/members', [PlaygroundMembershipController::class, 'mutate'])->name('memberships.store');
            Route::put('/manage/members/{membershipId}', [PlaygroundMembershipController::class, 'mutate'])->name('memberships.update');
            Route::delete('/manage/members/{membershipId}', [PlaygroundMembershipController::class, 'mutate'])->name('memberships.destroy');
            Route::get('/audit', [PlaygroundAuditController::class, 'index'])->name('audit.index');
            Route::post('/audit/exports', [PlaygroundAuditController::class, 'store'])->name('audit-exports.store');
            Route::get('/audit/exports/{exportId}', [AuditExportController::class, 'show'])->name('audit-exports.show');
            Route::get('/resources/{resource}', [PlaygroundController::class, 'resource'])->name('resource');
            Route::post('/resources/{resource}/evaluate', [PlaygroundController::class, 'evaluate'])->name('evaluate');
            Route::get('/resources/{resource}/policies', [PlaygroundPolicyController::class, 'index'])->name('policies.index');
            Route::get('/resources/{resource}/policies/history', [PolicyHistoryController::class, 'index'])->name('policies.history');
            Route::get('/resources/{resource}/policies/history/{version}', [PolicyHistoryController::class, 'preview'])->whereNumber('version')->name('policies.history.preview');
            Route::post('/resources/{resource}/policies/history/{version}/restore', [PolicyHistoryController::class, 'restore'])->whereNumber('version')->name('policies.restore');
            Route::post('/resources/{resource}/policies/preview', [PlaygroundPolicyController::class, 'preview'])->name('policies.preview.store');
            Route::put('/resources/{resource}/policies/{policy}/preview', [PlaygroundPolicyController::class, 'preview'])->name('policies.preview.update');
            Route::delete('/resources/{resource}/policies/{policy}/preview', [PlaygroundPolicyController::class, 'preview'])->name('policies.preview.destroy');
            Route::get('/manage/resources', [PlaygroundCatalogController::class, 'index'])->name('resources.index');
            Route::get('/manage/resources/{resource}/edit', [PlaygroundCatalogController::class, 'edit'])->name('resources.edit');
            Route::post('/manage/resources', [PlaygroundCatalogController::class, 'mutate'])->name('resources.store');
            Route::put('/manage/resources/{resourceId}', [PlaygroundCatalogController::class, 'mutate'])->name('resources.update');
            Route::delete('/manage/resources/{resourceId}', [PlaygroundCatalogController::class, 'mutate'])->name('resources.destroy');
            Route::post('/resources/{resourceId}/policies', [PlaygroundCatalogController::class, 'mutate'])->name('policies.store');
            Route::put('/resources/{resourceId}/policies/{policyId}', [PlaygroundCatalogController::class, 'mutate'])->name('policies.update');
            Route::delete('/resources/{resourceId}/policies/{policyId}', [PlaygroundCatalogController::class, 'mutate'])->name('policies.destroy');
        });
});
