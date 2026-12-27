<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(getenv('AUTHZ_POSTGRES_TEST') === '1' ? DatabaseTransactions::class : RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    $this->org = Organization::factory()->create();
    $this->owner = User::factory()->create();
    $this->admin = User::factory()->create();
    $this->resource = app(OrganizationContext::class)->run($this->org->id, function (): Resource {
        Membership::factory()->for($this->org)->for($this->owner)->create(['role' => OrganizationRole::OrgOwner]);
        Membership::factory()->for($this->org)->for($this->admin)->create(['role' => OrganizationRole::OrgAdmin]);

        return Resource::factory()->for($this->org)->create();
    });
    $this->address = [$this->org, $this->resource];
    $this->actingAsVerified($this->admin)->post(route('playground.policies.store', $this->address), [
        'action' => 'write', 'role' => 'member', 'effect' => 'allow', 'environment' => 'testing',
        'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect();
    $this->versions = DB::table('policy_versions')->where('resource_id', $this->resource->id);
    $this->first = (clone $this->versions)->sole();
    $this->target = [...$this->address, $this->first->id];
    $this->preview = route('playground.policies.history.preview', $this->target);
    $this->restore = route('playground.policies.restore', $this->target);
    $this->actingAsVerified($this->owner);
});

test('owners preview and restore a prior grant once while retaining every version', function (): void {
    $this->put(route('playground.policies.update', [...$this->address, $this->first->policy_id]), [
        'role' => 'member', 'action' => 'write', 'effect' => 'deny', 'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect();
    $history = route('playground.policies.history', $this->address);
    $this->get($history)->assertOk()->assertSee($this->preview);
    $preview = $this->get($this->preview)->assertOk()->assertSee('Access granted')->assertSee($this->restore)
        ->assertSee('Restore as new version')->assertDontSee('name="_method"', false);
    expect($this->versions->count())->toBe(2);
    $input = $preview->viewData('fields') + ['idempotency_key' => (string) Str::uuid(), 'role' => 'viewer'];
    $this->post($this->restore, $input)->assertRedirect($history);
    $this->post($this->restore, $input)->assertRedirect($history);
    $this->assertDatabaseHas('policies', ['id' => $this->first->policy_id, 'role' => 'member', 'effect' => 'allow', 'environment' => 'testing']);
    expect($this->versions->orderBy('id')->pluck('change')->all())->toBe(['created', 'updated', 'restored']);
    $this->assertDatabaseHas('policy_versions', ['restored_from' => $this->first->id]);
    $this->assertDatabaseCount('audit_logs', 3);
    $this->get(route('playground.audit.index', $this->org))->assertOk()->assertSee('Policy restored');
});

test('deletion invalidates stale previews and a fresh preview can recover the policy', function (): void {
    $fields = $this->get($this->preview)->assertOk()->viewData('fields');
    $this->delete(route('playground.policies.destroy', [...$this->address, $this->first->policy_id]), [
        'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect();
    $this->post($this->restore, $fields + ['idempotency_key' => (string) Str::uuid()])->assertStatus(409);
    $fresh = $this->get($this->preview)->assertOk()->assertSee('Access granted')->viewData('fields');
    $this->post($this->restore, $fresh + ['idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $this->assertDatabaseHas('policies', ['id' => $this->first->policy_id, 'effect' => 'allow']);
    expect($this->versions->count())->toBe(3);
});

test('admins and unrelated resources cannot restore history', function (): void {
    $input = ['expected_version' => $this->first->id, 'idempotency_key' => (string) Str::uuid()];
    $this->actingAsVerified($this->admin)->get($this->preview)->assertForbidden();
    $this->post($this->restore, $input)->assertForbidden();
    $other = app(OrganizationContext::class)->run($this->org->id, fn (): Resource => Resource::factory()->for($this->org)->create());
    $this->actingAsVerified($this->owner)->post(route('playground.policies.restore', [$this->org, $other, $this->first->id]), $input)->assertNotFound();
    $this->get(route('playground.policies.history', [Organization::factory()->create(), $this->resource]))->assertNotFound();
    expect($this->versions->count())->toBe(1);
});
