<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Http\Middleware\ResolveOrganization;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

uses(getenv('AUTHZ_POSTGRES_TEST') === '1' ? DatabaseTransactions::class : RefreshDatabase::class);

function createOrganizationMembership(Organization $organization, User $user): Membership
{
    return app(OrganizationContext::class)->run(
        $organization->getKey(),
        static fn (): Membership => Membership::factory()->for($organization)->for($user)->create(),
    );
}

test('organization requests require a valid bearer token', function () {
    $organization = Organization::factory()->create();
    $user = User::factory()->create();
    createOrganizationMembership($organization, $user);
    $url = route('api.v1.organizations.show', $organization, absolute: false);

    $this->getJson($url)->assertUnauthorized();
    $this->getJson($url, ['Authorization' => 'Bearer invalid'])->assertUnauthorized();
    $this->actingAs($user, 'web')->getJson($url)->assertUnauthorized();
});

test('a bearer token only grants access through current organization membership', function () {
    $user = User::factory()->create();
    $firstOrganization = Organization::factory()->create();
    $secondOrganization = Organization::factory()->create();
    $foreignOrganization = Organization::factory()->create();
    $membership = createOrganizationMembership($firstOrganization, $user);
    createOrganizationMembership($secondOrganization, $user);
    $headers = ['Authorization' => 'Bearer '.$user->createToken('tenancy-test')->plainTextToken];
    $context = app(OrganizationContext::class);
    $firstUrl = route('api.v1.organizations.show', $firstOrganization, absolute: false);

    $this->getJson($firstUrl, $headers)
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $firstOrganization->id, 'name' => $firstOrganization->name]]);
    expect($context->id())->toBeNull();

    $this->getJson(route('api.v1.organizations.show', $secondOrganization, absolute: false), $headers)
        ->assertOk()
        ->assertJsonPath('data.id', $secondOrganization->id);
    expect($context->id())->toBeNull();

    $this->getJson(route('api.v1.organizations.show', $foreignOrganization, absolute: false), $headers)
        ->assertNotFound();
    expect($context->id())->toBeNull();

    $context->run($firstOrganization->id, static fn () => $membership->delete());
    $this->getJson($firstUrl, $headers)->assertNotFound();
    expect($context->id())->toBeNull();
});

test('tenant-owned bindings resolve after membership and still require policy authorization', function () {
    Route::get('/api/v1/organizations/{organization}/test-memberships/{membership}',
        static fn (string $organization, Membership $membership): Response => response()->noContent())
        ->middleware(['api', 'auth:sanctum', ResolveOrganization::class, 'can:view,membership']);

    $user = User::factory()->create();
    $organization = Organization::factory()->create();
    $foreignOrganization = Organization::factory()->create();
    $ownMembership = createOrganizationMembership($organization, $user);
    $otherMembership = createOrganizationMembership($organization, User::factory()->create());
    $foreignMembership = createOrganizationMembership($foreignOrganization, $user);
    $headers = ['Authorization' => 'Bearer '.$user->createToken('tenancy-test')->plainTextToken];
    $url = '/api/v1/organizations/'.$organization->id.'/test-memberships/';

    $this->getJson($url.$ownMembership->id, $headers)->assertNoContent();
    $this->getJson($url.$otherMembership->id, $headers)->assertForbidden();
    $this->getJson($url.$foreignMembership->id, $headers)->assertNotFound();
});

test('membership reads and instance writes fail closed outside their organization', function () {
    $user = User::factory()->create();
    $organization = Organization::factory()->create();
    $foreignOrganization = Organization::factory()->create();
    $membership = createOrganizationMembership($organization, $user);
    $context = app(OrganizationContext::class);

    expect(Membership::query()->find($membership->id))->toBeNull();
    expect(fn () => $membership->delete())->toThrow(AuthorizationException::class);

    $context->run($foreignOrganization->id, function () use ($membership, $foreignOrganization): void {
        expect(Membership::query()->find($membership->id))->toBeNull();
        $membership->organization()->associate($foreignOrganization);
        expect(fn () => $membership->save())->toThrow(AuthorizationException::class);
    });

    $context->run($organization->id, function () use ($membership): void {
        expect(Membership::query()->findOrFail($membership->id)->role)->toBe(OrganizationRole::Member);
    });
});

test('membership is unique per user and organization and a failed unit of work releases context', function () {
    $user = User::factory()->create();
    $organization = Organization::factory()->create();
    $nextOrganization = Organization::factory()->create();
    createOrganizationMembership($organization, $user);
    $context = app(OrganizationContext::class);

    expect(fn () => DB::transaction(fn () => createOrganizationMembership($organization, $user)))
        ->toThrow(QueryException::class);
    expect($context->id())->toBeNull();

    $context->run($nextOrganization->id, function (): void {
        expect(Membership::query()->count())->toBe(0);
    });
    expect($context->id())->toBeNull();
});
