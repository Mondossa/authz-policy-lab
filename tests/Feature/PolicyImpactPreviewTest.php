<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Enums\PolicyEffect;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    $this->organization = Organization::factory()->create();
    $this->actor = User::factory()->create();
    $this->member = User::factory()->create();
    $this->context = app(OrganizationContext::class);
    $this->resource = $this->context->run($this->organization->id, function (): Resource {
        Membership::factory()->for($this->organization)->for($this->actor)->create(['role' => OrganizationRole::OrgOwner]);
        Membership::factory()->for($this->organization)->for($this->member)->create(['role' => OrganizationRole::Member]);

        return Resource::factory()->for($this->organization)->create(['owner_id' => $this->member->id]);
    });
    $this->address = [$this->organization, $this->resource];
    $this->grant = ['action' => 'write', 'role' => 'member', 'effect' => 'allow'];
    $this->actingAsVerified($this->actor);
});

test('an owner previews a write grant without publishing it', function (): void {
    $preview = route('playground.policies.preview.store', $this->address);
    $publish = route('playground.policies.store', $this->address);
    $editor = route('playground.policies.index', $this->address);
    $this->get($editor)->assertOk()->assertSee($preview)->assertSee('Preview changes');
    $response = $this->post($preview, $this->grant)->assertOk()->assertSee($publish)
        ->assertSee('Access granted')->assertSee('The proposed policy grants this access.');
    $rows = collect($response->viewData('comparison')['actions']['write']);
    $member = $rows->firstWhere('role', OrganizationRole::Member);
    $viewer = $rows->firstWhere('role', OrganizationRole::Viewer);
    expect($member['current'])->toBe(['allowed' => false, 'reason' => 'No policy grants this access.'])
        ->and($member['proposed']['allowed'])->toBeTrue()
        ->and($viewer['proposed'])->toBe($viewer['current'])
        ->and($viewer['proposed']['allowed'])->toBeFalse();

    foreach (['policies', 'audit_logs', 'idempotency_keys', 'jobs'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }

    $this->post($publish, $response->viewData('fields') + ['idempotency_key' => (string) Str::uuid()])
        ->assertRedirect($editor)->assertStatus(303);
    $this->assertDatabaseHas('policies', $this->grant + ['resource_id' => $this->resource->id]);
    foreach (['audit_logs', 'idempotency_keys', 'jobs'] as $table) {
        $this->assertDatabaseCount($table, 1);
    }
});

test('an admin previews replacement and removal with deny precedence and ownership conditions', function (): void {
    [$deny, $grant] = $this->context->run($this->organization->id, function (): array {
        Membership::query()->whereBelongsTo($this->actor)->firstOrFail()->update(['role' => OrganizationRole::OrgAdmin]);
        $policies = Policy::factory()->for($this->organization)->for($this->resource)->state([
            'role' => OrganizationRole::Member, 'action' => 'write',
        ]);

        return [
            $policies->create(['effect' => PolicyEffect::Deny]),
            $policies->create(['effect' => PolicyEffect::Allow]),
        ];
    });

    $response = $this->put(route('playground.policies.preview.update', [...$this->address, $deny]), [
        'action' => 'read', 'role' => 'member', 'effect' => 'allow', 'owner_only' => '1',
    ])->assertOk()->assertSee('takes precedence over any grant');
    $impact = $response->viewData('comparison')['actions'];
    $write = collect($impact['write'])->firstWhere('role', OrganizationRole::Member);
    $read = collect($impact['read'])->firstWhere('role', OrganizationRole::Member);
    $ownerRead = collect($impact['read'])->firstWhere('owns_resource', true);
    expect($write['current']['allowed'])->toBeFalse()
        ->and($write['proposed']['reason'])->toBe('Policy #'.$grant->id.' grants this access.')
        ->and($read['proposed']['reason'])->toContain('requires resource ownership')
        ->and($ownerRead['proposed']['allowed'])->toBeTrue();

    $this->delete(route('playground.policies.preview.destroy', [...$this->address, $deny]))
        ->assertOk()->assertSee('Publish removal')->assertSee('Access granted');
    $this->assertDatabaseHas('policies', ['id' => $deny->id, 'action' => 'write', 'effect' => 'deny']);
    $this->assertDatabaseCount('policies', 2);
    $this->assertDatabaseCount('audit_logs', 0);
    $this->assertDatabaseCount('idempotency_keys', 0);
});

test('preview authorization and bindings stay within the active organization and resource', function (): void {
    $foreign = Organization::factory()->create();
    [$foreignResource, $foreignPolicy] = $this->context->run($foreign->id, function () use ($foreign): array {
        $resource = Resource::factory()->for($foreign)->create();

        return [$resource, Policy::factory()->for($foreign)->for($resource)->create()];
    });
    $otherPolicy = $this->context->run($this->organization->id, function (): Policy {
        $otherResource = Resource::factory()->for($this->organization)->create();

        return Policy::factory()->for($this->organization)->for($otherResource)->create();
    });

    $this->post(route('playground.policies.preview.store', [$foreign, $foreignResource]), $this->grant)->assertNotFound();
    $this->post(route('playground.policies.preview.store', [$this->organization, $foreignResource]), $this->grant)->assertNotFound();
    foreach ([$foreignPolicy, $otherPolicy] as $unrelatedPolicy) {
        $change = [...$this->address, $unrelatedPolicy];
        $this->put(route('playground.policies.preview.update', $change), $this->grant)->assertNotFound();
        $this->delete(route('playground.policies.preview.destroy', $change))->assertNotFound();
    }

    $this->actingAs($this->member, 'web');
    $this->post(route('playground.policies.preview.store', $this->address), $this->grant)->assertForbidden();
    $this->context->run($this->organization->id, function (): void {
        Membership::query()->whereBelongsTo($this->member)->firstOrFail()->update(['role' => OrganizationRole::Auditor]);
    });
    $this->post(route('playground.policies.preview.store', $this->address), $this->grant)->assertForbidden();
    $this->assertDatabaseCount('audit_logs', 0);
});

test('preview enforces the existing policy validation rules', function (): void {
    $this->post(route('playground.policies.preview.store', $this->address), [
        'role' => 'member', 'action' => 'write', 'effect' => 'maybe',
        'starts_at' => '2026-01-02T00:00:00Z', 'ends_at' => '2026-01-01T00:00:00Z',
    ])->assertRedirect(route('playground.policies.index', $this->address))->assertSessionHasErrors(['effect', 'ends_at']);
    $this->assertDatabaseCount('policies', 0);
});
