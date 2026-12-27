<?php

declare(strict_types=1);

use App\Actions\EvaluatePolicyAction;
use App\Enums\OrganizationRole;
use App\Enums\PolicyEffect;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(getenv('AUTHZ_POSTGRES_TEST') === '1' ? DatabaseTransactions::class : RefreshDatabase::class);

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->actor = User::factory()->withTwoFactor()->create();
    $this->context = app(OrganizationContext::class);
    $this->context->run($this->organization->id, function (): void {
        $this->membership = Membership::factory()->for($this->organization)->for($this->actor)->create();
        $this->resource = Resource::factory()->for($this->organization)->for($this->actor, 'owner')->create();
    });
    $this->headers = ['Authorization' => 'Bearer '.$this->actor->createToken('evaluation-test')->plainTextToken];
    $this->evaluateUrl = route('api.v1.organizations.resources.evaluate', [$this->organization, $this->resource], absolute: false);
});

test('evaluation denies unless a rule matches the actor role and requested action', function () {
    $this->postJson($this->evaluateUrl, ['action' => 'read'], $this->headers)
        ->assertOk()->assertExactJson(['data' => ['allowed' => false]]);

    $this->context->run($this->organization->id, function (): void {
        $factory = Policy::factory()->for($this->organization)->for($this->resource);
        $factory->create(['role' => OrganizationRole::OrgAdmin]);
        $factory->create(['action' => 'write']);
    });

    $this->postJson($this->evaluateUrl, ['action' => 'read'], $this->headers)
        ->assertOk()->assertJsonPath('data.allowed', false);
});

test('matching deny takes precedence over matching allow regardless of insertion order', function (array $effects) {
    $this->context->run($this->organization->id, function () use ($effects): void {
        $factory = Policy::factory()->for($this->organization)->for($this->resource);
        foreach ($effects as $effect) {
            $factory->create(['effect' => $effect]);
        }
    });

    $this->postJson($this->evaluateUrl, ['action' => 'read'], $this->headers)
        ->assertOk()->assertJsonPath('data.allowed', false);
})->with([
    'deny first' => [[PolicyEffect::Deny, PolicyEffect::Allow]],
    'allow first' => [[PolicyEffect::Allow, PolicyEffect::Deny]],
]);

test('evaluation uses server time environment and persisted ownership', function () {
    $this->travelTo(CarbonImmutable::parse('2026-07-15 10:15:00', 'UTC'));
    $this->context->run($this->organization->id, function (): void {
        $factory = Policy::factory()->for($this->organization)->for($this->resource);
        $factory->create([
            'environment' => 'testing',
            'starts_at' => '2026-07-15 10:00:00',
            'ends_at' => '2026-07-15 11:00:00',
            'owner_only' => true,
        ]);
        $factory->create(['effect' => PolicyEffect::Deny, 'environment' => 'production']);
    });

    $this->postJson($this->evaluateUrl, ['action' => 'read', 'environment' => 'production'], $this->headers)
        ->assertOk()->assertJsonPath('data.allowed', true);

    $this->travelTo(CarbonImmutable::parse('2026-07-15 11:00:00', 'UTC'));
    $this->postJson($this->evaluateUrl, ['action' => 'read', 'time' => '2026-07-15T10:15:00Z'], $this->headers)
        ->assertOk()->assertJsonPath('data.allowed', false);

    $this->travelTo(CarbonImmutable::parse('2026-07-15 10:15:00', 'UTC'));
    $this->context->run($this->organization->id, function (): void {
        $this->resource->owner()->dissociate();
        $this->resource->save();
    });
    $this->postJson($this->evaluateUrl, ['action' => 'read', 'owner_id' => $this->actor->id], $this->headers)
        ->assertOk()->assertJsonPath('data.allowed', false);
});

test('evaluation validates action and requires authentication', function () {
    $this->postJson($this->evaluateUrl, ['action' => 'read'])->assertUnauthorized();
    $this->postJson($this->evaluateUrl, [], $this->headers)->assertUnprocessable()->assertJsonValidationErrors('action');
    $this->postJson($this->evaluateUrl, ['action' => 'Read everything'], $this->headers)
        ->assertUnprocessable()->assertJsonValidationErrors('action');
});

test('an active member can list resources in an empty organization', function () {
    $emptyOrganization = Organization::factory()->create();
    $this->context->run($emptyOrganization->id, fn (): Membership => Membership::factory()
        ->for($emptyOrganization)->for($this->actor)->create());

    $this->getJson(route('api.v1.organizations.resources.index', $emptyOrganization), $this->headers)
        ->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);
});

test('resources and policy evaluation stay scoped to the selected organization', function () {
    $otherOrganization = Organization::factory()->create();
    $otherResource = $this->context->run($otherOrganization->id, function () use ($otherOrganization): Resource {
        Membership::factory()->for($otherOrganization)->for($this->actor)->create();

        return Resource::factory()->for($otherOrganization)->create();
    });
    $otherResourceUnderCurrentOrganization = [$this->organization, $otherResource];

    $this->getJson(route('api.v1.organizations.resources.index', $this->organization), $this->headers)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->resource->id);
    $this->getJson(route('api.v1.organizations.resources.show', [$this->organization, $this->resource]), $this->headers)
        ->assertOk()->assertExactJson(['data' => ['id' => $this->resource->id, 'name' => $this->resource->name]]);
    $this->getJson(route('api.v1.organizations.resources.show', $otherResourceUnderCurrentOrganization), $this->headers)
        ->assertNotFound();
    $this->getJson(route('api.v1.organizations.resources.show', [$this->organization, '9223372036854775808']), $this->headers)
        ->assertNotFound();
    $this->getJson(route('api.v1.organizations.resources.policies.index', $otherResourceUnderCurrentOrganization), $this->headers)
        ->assertNotFound();
    $this->postJson(route('api.v1.organizations.resources.evaluate', $otherResourceUnderCurrentOrganization), ['action' => 'read'], $this->headers)
        ->assertNotFound();
    expect(app(EvaluatePolicyAction::class)->handle($this->actor, $this->resource, 'read'))->toBeFalse();
});

test('only organization owners and admins can list resource policies', function (OrganizationRole $role, bool $allowed) {
    $policy = $this->context->run($this->organization->id, function () use ($role): Policy {
        $this->membership->update(['role' => $role]);

        return Policy::factory()->for($this->organization)->for($this->resource)->create();
    });
    $url = route('api.v1.organizations.resources.policies.index', [$this->organization, $this->resource]);
    $response = $this->getJson($url, $this->headers);

    if ($allowed) {
        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $policy->id);
    } else {
        $response->assertForbidden();
    }
})->with([
    'owner' => [OrganizationRole::OrgOwner, true],
    'admin' => [OrganizationRole::OrgAdmin, true],
    'member' => [OrganizationRole::Member, false],
    'auditor' => [OrganizationRole::Auditor, false],
    'viewer' => [OrganizationRole::Viewer, false],
]);

test('the database rejects policies attached to a resource from another organization', function () {
    $otherOrganization = Organization::factory()->create();

    expect(fn () => $this->context->run(
        $otherOrganization->id,
        fn () => DB::transaction(fn () => Policy::factory()->for($otherOrganization)->for($this->resource)->create()),
    ))->toThrow(QueryException::class);
});
