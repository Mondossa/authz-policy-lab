<?php

declare(strict_types=1);

use App\Actions\EvaluatePolicyAction;
use App\Actions\ManageInvitation;
use App\Enums\OrganizationRole;
use App\Models\AccessRequest;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(getenv('AUTHZ_POSTGRES_TEST') === '1' ? DatabaseTransactions::class : RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    $this->freezeSecond();
    $this->org = Organization::factory()->create();
    $this->context = app(OrganizationContext::class);
    $this->context->run($this->org->id, function (): void {
        foreach (['owner' => OrganizationRole::OrgOwner, 'member' => OrganizationRole::Member, 'peer' => OrganizationRole::Member, 'viewer' => OrganizationRole::Viewer, 'admin' => OrganizationRole::OrgAdmin, 'auditor' => OrganizationRole::Auditor] as $key => $role) {
            $this->$key = User::factory()->create(['name' => ucfirst($key).' Person']);
            $this->{$key.'Seat'} = Membership::factory()->for($this->org)->for($this->$key)->create(['role' => $role]);
        }

        $this->resource = Resource::factory()->for($this->org)->create(['name' => 'Project brief', 'owner_id' => $this->member->id]);
    });

    $this->url = route('playground.duties.index', $this->org);
    $this->pair = ['resource_id' => $this->resource->id, 'first_action' => 'read', 'second_action' => 'write', 'reason' => 'Independent oversight'];
    $this->key = ['idempotency_key' => (string) Str::uuid()];
    $this->activate = function (): void {
        $this->actingAsVerified($this->owner)->get($this->url)->assertOk();
        $preview = $this->post($this->url.'/preview', $this->pair)->assertOk()->assertSee('No current conflicts')->viewData('preview');
        $fields = $this->pair + $this->key + ['preview' => $preview];
        $this->post($this->url, $fields)->assertRedirect($this->url);
        $this->post($this->url, $fields)->assertRedirect();
        $this->assertDatabaseCount('duty_rules', 1);
    };
    $this->context->run($this->org->id, fn () => Policy::factory()->for($this->org)->for($this->resource)->create());
});

it('rolls back conflicting policy and temporary approvals and preserves the audit trail', function (): void {
    ($this->activate)();
    $this->actingAsVerified($this->admin)->post(route('playground.policies.store', [$this->org, $this->resource]), ['action' => 'write', 'effect' => 'allow', 'role' => 'member'] + $this->key)->assertSessionHasErrors('duties');
    $this->assertDatabaseCount('policies', 1);
    $this->assertDatabaseCount('policy_versions', 0);
    $pending = $this->context->run($this->org->id, fn () => AccessRequest::factory()->create(['resource_id' => $this->resource->id, 'membership_id' => $this->memberSeat->id]));
    $this->actingAsVerified($this->owner)->post(route('playground.access.approve', [$this->org, $pending]), $this->key)->assertSessionHasErrors('duties');
    $this->assertDatabaseHas('access_requests', ['id' => $pending->id, 'decision' => null]);
    $this->assertDatabaseCount('audit_logs', 1);
    $this->delete($this->url.'/'.DB::table('duty_rules')->sole()->id, ['confirm_remove' => 1] + $this->key)->assertRedirect();
    $this->assertDatabaseCount('duty_rules', 0);
    $this->assertDatabaseCount('audit_logs', 2);
});

it('blocks scheduled overlaps for a single action lookup and recovers at expiry', function (): void {
    $this->context->run($this->org->id, fn () => Policy::factory()->for($this->org)->for($this->resource)->create(['action' => 'write', 'owner_only' => true, 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]));
    ($this->activate)();
    $this->travel(1)->hour();
    $this->get($this->url)->assertSee('Blocked conflicts');
    $this->get(route('playground.permissions.index', $this->org).'?action=read')->assertSee('Separation of duties #');
    $this->context->run($this->org->id, function (): void {
        $check = app(EvaluatePolicyAction::class);
        expect($check->handle($this->member, $this->resource, 'read'))->toBeFalse()
            ->and($check->handle($this->member, $this->resource, 'write'))->toBeFalse()
            ->and($check->handle($this->peer, $this->resource, 'read'))->toBeTrue();
        $this->travel(1)->hour();
        expect($check->handle($this->member, $this->resource, 'read'))->toBeTrue();
    });
});

it('keeps previews read only and rejects stale activation, foreign targets and unauthorized changes', function (): void {
    $this->actingAsVerified($this->owner);
    $token = $this->post($this->url.'/preview', $this->pair)->viewData('preview');
    $this->context->run($this->org->id, fn () => Policy::factory()->for($this->org)->for($this->resource)->create(['action' => 'write']));
    $this->post($this->url.'/preview', $this->pair)->assertSee('Member Person')->assertDontSee('Activate rule');
    $this->post($this->url, $this->pair + $this->key + ['preview' => $token])->assertSessionHasErrors('preview');
    $other = Organization::factory()->create();
    $foreign = $this->context->run($other->id, fn () => Resource::factory()->for($other)->create());
    $this->post($this->url.'/preview', ['resource_id' => $foreign->id] + $this->pair)->assertNotFound();
    foreach ([$this->admin, $this->auditor] as $actor) {
        $this->actingAsVerified($actor)->get($this->url)->assertOk()->assertDontSee('Preview conflicts');
        $this->post($this->url.'/preview', $this->pair)->assertForbidden();
        $this->post($this->url, $this->pair + $this->key)->assertForbidden();
    }
    $this->actingAs($this->member, 'web')->get($this->url)->assertForbidden();
    $this->assertDatabaseCount('duty_rules', 0);
    $this->assertDatabaseCount('audit_logs', 0);
});

it('rejects a conflicting role at membership change and invitation acceptance', function (): void {
    $this->context->run($this->org->id, function (): void {
        $this->viewerSeat->delete();
        foreach (['read', 'write'] as $action) {
            Policy::factory()->for($this->org)->for($this->resource)->create(['role' => OrganizationRole::Viewer, 'action' => $action]);
        }
    });
    ($this->activate)();
    $this->put(route('playground.memberships.update', [$this->org, $this->memberSeat]), ['role' => 'viewer'] + $this->key)->assertSessionHasErrors('duties');
    $this->assertDatabaseHas('memberships', ['id' => $this->memberSeat->id, 'role' => 'member']);
    $this->post(route('playground.memberships.invite', $this->org), ['role' => 'viewer', 'email' => 'newperson@example.test'] + $this->key)->assertRedirect();
    $invitation = DB::table('invitations')->sole();
    expect(fn () => app(ManageInvitation::class)->accept($this->org->id, $invitation->id, null, ['name' => 'New Person', 'password' => 'testing-only-passphrase'] + $this->key))->toThrow(ValidationException::class, 'Separation of duties');
    $this->assertDatabaseMissing('users', ['email' => 'newperson@example.test']);
    $this->assertDatabaseCount('invitations', 1);
});
