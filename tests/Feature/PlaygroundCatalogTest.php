<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('admins can manage resources and their policies within their own organization', function () {
    $this->withoutVite();
    $organization = Organization::factory()->create();
    $foreignOrganization = Organization::factory()->create();
    $admin = User::factory()->create();
    $member = User::factory()->create();
    $outsider = User::factory()->create(['name' => 'Outside teammate']);
    $context = app(OrganizationContext::class);
    $context->run($organization->id, function () use ($organization, $admin, $member): void {
        Membership::factory()->for($organization)->for($admin)->create(['role' => OrganizationRole::OrgAdmin]);
        Membership::factory()->for($organization)->for($member)->create();
    });
    $foreign = $context->run($foreignOrganization->id, function () use ($foreignOrganization, $outsider): Resource {
        Membership::factory()->for($foreignOrganization)->for($outsider)->create();

        return Resource::factory()->for($foreignOrganization)->create(['name' => 'Foreign checklist']);
    });

    $dashboard = route('playground.resources.index', $organization);
    $store = route('playground.resources.store', $organization);
    $create = ['name' => 'Release checklist', 'owner_id' => $member->id, 'idempotency_key' => (string) Str::uuid()];
    $this->actingAs($member, 'web')->get($dashboard)->assertForbidden();
    $this->post($store, $create)->assertForbidden();

    $this->actingAsVerified($admin)->get(route('playground.organization', $organization))->assertSee('Manage resources');
    $this->get($dashboard)->assertOk()->assertSee('Create resource')->assertDontSee('Foreign checklist')->assertDontSee('Outside teammate');
    $this->get(route('playground.resources.edit', [$organization, $foreign]))->assertNotFound();
    $this->put(route('playground.resources.update', [$organization, $foreign]), $create)->assertNotFound();
    $this->from($dashboard)->post($store, ['owner_id' => $outsider->id] + $create)
        ->assertRedirect($dashboard)->assertSessionHasErrors('owner_id');
    $this->post($store, $create)->assertRedirect($dashboard)->assertStatus(303);
    $this->post($store, $create)->assertRedirect($dashboard);
    $this->assertDatabaseCount('resources', 2);

    $resource = $context->run($organization->id, fn (): Resource => Resource::query()->sole());
    expect($resource->owner_id)->toBe($member->id);
    $address = [$organization, $resource];
    $editor = route('playground.policies.index', $address);
    $edit = route('playground.resources.edit', $address);
    $this->get($dashboard)->assertOk()->assertSee('Release checklist')->assertSee($editor);
    $this->get($edit)->assertOk()->assertSee('Edit Release checklist');
    $this->put(route('playground.resources.update', $address), [
        'name' => 'Launch checklist', 'owner_id' => $admin->id, 'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect($dashboard);
    $this->assertDatabaseHas('resources', ['id' => $resource->id, 'name' => 'Launch checklist', 'owner_id' => $admin->id]);

    $this->get($editor)->assertOk();
    $this->post(route('playground.policies.store', $address), [
        'action' => 'read', 'role' => 'member', 'effect' => 'allow', 'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect($editor);
    $this->assertDatabaseCount('policies', 1);

    $delete = route('playground.resources.destroy', $address);
    $key = ['idempotency_key' => (string) Str::uuid()];
    $this->from($edit)->delete($delete, $key)->assertRedirect($edit)->assertSessionHasErrors('confirm_delete');
    $this->assertDatabaseCount('resources', 2);
    $this->delete($delete, $key + ['confirm_delete' => '1'])->assertRedirect($dashboard);
    $this->delete($delete, $key + ['confirm_delete' => '1'])->assertRedirect($dashboard);
    $this->assertDatabaseMissing('resources', ['id' => $resource->id]);
    $this->assertDatabaseHas('resources', ['id' => $foreign->id]);
    $this->assertDatabaseCount('policies', 0);
    $this->assertDatabaseCount('audit_logs', 4);
});
