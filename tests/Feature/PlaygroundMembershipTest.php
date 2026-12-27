<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->organization = Organization::factory()->create();
    $this->owner = User::factory()->create();
    $this->admin = User::factory()->create();
    $this->context = app(OrganizationContext::class);
    $this->context->run($this->organization->id, function (): void {
        $this->ownership = Membership::factory()->for($this->organization)->for($this->owner)->create(['role' => OrganizationRole::OrgOwner]);
        Membership::factory()->for($this->organization)->for($this->admin)->create(['role' => OrganizationRole::OrgAdmin]);
    });
    $this->dashboard = route('playground.memberships.index', $this->organization);
    $this->store = route('playground.memberships.store', $this->organization);
});

test('an owner can add a member change the role and revoke web and API access', function () {
    $user = User::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $this->context->run($otherOrganization->id, fn () => Membership::factory()->for($otherOrganization)->for($user)->create());
    $token = $user->createToken('membership-test')->plainTextToken;
    $organizationUrl = route('playground.organization', $this->organization);
    $apiUrl = route('api.v1.organizations.show', $this->organization);
    $add = ['email' => $user->email, 'role' => 'member', 'idempotency_key' => (string) Str::uuid()];

    $this->actingAsVerified($this->owner)->get($organizationUrl)->assertSee('Manage members');
    $this->get($this->dashboard)->assertOk()->assertSee('Add a member');
    $this->post($this->store, $add)->assertRedirect($this->dashboard)->assertStatus(303);
    $this->post($this->store, $add)->assertRedirect($this->dashboard);

    $membership = $this->context->run($this->organization->id,
        fn (): Membership => Membership::query()->whereBelongsTo($user)->sole());
    $this->get($this->dashboard)->assertSee($user->email);
    $this->put(route('playground.memberships.update', [$this->organization, $membership]), [
        'role' => 'auditor', 'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect($this->dashboard);
    $this->assertDatabaseHas('memberships', ['id' => $membership->id, 'role' => 'auditor']);

    $this->actingAs($user, 'web')->get(route('playground.audit.index', $this->organization))->assertOk();
    $this->getJson($apiUrl, ['Authorization' => 'Bearer '.$token])->assertOk();

    $remove = route('playground.memberships.destroy', [$this->organization, $membership]);
    $payload = ['confirm_revoke' => '1', 'idempotency_key' => (string) Str::uuid()];
    $this->actingAsVerified($this->owner)->delete($remove, $payload)->assertRedirect($this->dashboard);
    $this->delete($remove, $payload)->assertRedirect($this->dashboard);
    $this->assertDatabaseMissing('memberships', ['id' => $membership->id]);
    $this->assertDatabaseCount('audit_logs', 3);

    $this->actingAs($user, 'web')->get($organizationUrl)->assertNotFound();
    $this->get(route('playground.organization', $otherOrganization))->assertOk();
    app('auth')->forgetGuards();
    $this->getJson($apiUrl, ['Authorization' => 'Bearer '.$token])->assertNotFound();
});

test('only owners manage memberships and the last owner and other organizations are protected', function () {
    $outsider = User::factory()->create();
    $foreignOrganization = Organization::factory()->create();
    $foreign = $this->context->run($foreignOrganization->id, fn (): Membership => Membership::factory()->for($foreignOrganization)->for($outsider)->create());
    $change = ['role' => 'member', 'idempotency_key' => (string) Str::uuid()];
    $revoke = ['confirm_revoke' => '1', 'idempotency_key' => (string) Str::uuid()];
    $ownerAddress = [$this->organization, $this->ownership];
    $updateOwner = route('playground.memberships.update', $ownerAddress);
    $removeOwner = route('playground.memberships.destroy', $ownerAddress);

    $this->actingAsVerified($this->admin)->get(route('playground.organization', $this->organization))->assertDontSee('Manage members');
    $this->get($this->dashboard)->assertForbidden();
    $this->post($this->store, $change + ['email' => $outsider->email])->assertForbidden();
    $this->put($updateOwner, $change)->assertForbidden();
    $this->delete($removeOwner, $revoke)->assertForbidden();

    $this->actingAsVerified($this->owner)->from($this->dashboard)->put($updateOwner, $change)
        ->assertRedirect($this->dashboard)->assertSessionHasErrors('owner');
    $this->from($this->dashboard)->delete($removeOwner, $revoke)
        ->assertRedirect($this->dashboard)->assertSessionHasErrors('owner');
    $this->put(route('playground.memberships.update', [$this->organization, $foreign]), $change)->assertNotFound();
    $this->delete(route('playground.memberships.destroy', [$this->organization, $foreign]), $revoke)->assertNotFound();
    $this->assertDatabaseHas('memberships', ['id' => $this->ownership->id, 'role' => 'org_owner']);
    $this->assertDatabaseHas('memberships', ['id' => $foreign->id, 'role' => 'member']);
    $this->assertDatabaseCount('audit_logs', 0);
});
