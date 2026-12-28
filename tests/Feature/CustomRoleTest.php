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
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

    $this->url = route('playground.roles.index', $this->org);
    $this->key = fn (): array => ['idempotency_key' => (string) Str::uuid()];
    $this->create = function (string $name = 'Finance'): string {
        $data = ['name' => $name] + ($this->key)();
        $result = $this->post($this->url, $data)->assertRedirect();
        $this->post($this->url, $data)->assertRedirect();

        return $result->headers->get('Location');
    };
    $this->add = ['membership_id' => $this->memberSeat->id];
    $this->grant = ['resource_id' => $this->resource->id, 'action' => 'write'];
    $this->allows = function (User $actor, string $action = 'write'): bool {
        return $this->context->run($this->org->id, fn () => app(EvaluatePolicyAction::class)->handle($actor, $this->resource, $action));
    };
});

it('assigns multiple custom roles independently while preserving denials and built-in roles', function (): void {
    $this->actingAsVerified($this->owner)->get($this->url)->assertOk()->assertSee('Create role');
    $first = ($this->create)('Editor');
    $second = ($this->create)('Publisher');
    foreach ([$first, $second] as $role) {
        $this->post($role.'/members', $this->add + ($this->key)())->assertRedirect($role);
        $this->post($role.'/grants', $this->grant + ($this->key)())->assertRedirect($role);
        $this->get($role)->assertOk()->assertSee('Member Person')->assertSee('Project brief');
    }
    $this->assertDatabaseHas('memberships', ['id' => $this->memberSeat->id, 'role' => 'member']);
    $id = DB::table('teams')->where('name', 'Editor')->sole()->id;
    $this->actingAsVerified($this->admin)->get(route('playground.permissions.index', $this->org).'?custom_role='.$id)->assertOk()->assertSee('Inherited from custom role Editor')->assertSee('Inherited from custom role Publisher')->assertDontSee('Peer Person');
    expect(($this->allows)($this->member))->toBeTrue()->and(($this->allows)($this->peer))->toBeFalse();
    $this->actingAsVerified($this->owner)->delete($first.'/members/'.DB::table('team_members')->min('id'), ['confirm_remove' => 1] + ($this->key)())->assertRedirect();
    expect(($this->allows)($this->member))->toBeTrue();
    $this->delete($second.'/grants/'.DB::table('team_grants')->max('id'), ['confirm_remove' => 1] + ($this->key)())->assertRedirect();
    expect(($this->allows)($this->member))->toBeFalse();
    $this->post($second.'/grants', $this->grant + ($this->key)())->assertRedirect();
    $this->context->run($this->org->id, fn () => Policy::factory()->for($this->org)->for($this->resource)->create(['action' => 'write', 'effect' => PolicyEffect::Deny]));
    expect(($this->allows)($this->member))->toBeFalse();
    $this->get(route('playground.permissions.index', $this->org))->assertSee('Blocked custom role Publisher');
    $this->delete($second, ['confirm_remove' => 1] + ($this->key)())->assertRedirect();
    $this->assertDatabaseCount('team_members', 0);
});

it('allows only owners to manage custom roles and rejects team endpoint bypasses and foreign IDs', function (): void {
    $this->actingAsVerified($this->owner);
    $role = ($this->create)('Approver');
    $id = DB::table('teams')->sole()->id;
    $other = Organization::factory()->create();
    [$foreign,$resource] = $this->context->run($other->id, fn () => [Membership::factory()->for($other)->for($this->owner)->create(['role' => OrganizationRole::OrgOwner]), Resource::factory()->for($other)->create()]);
    $this->get(route('playground.roles.show', [$other, $id]))->assertNotFound();
    $this->post($role.'/members', ['membership_id' => $foreign->id] + ($this->key)())->assertNotFound();
    $this->post($role.'/grants', ['resource_id' => $resource->id] + $this->grant + ($this->key)())->assertNotFound();
    foreach ([$this->admin, $this->member, $this->viewer, $this->auditor] as $actor) {
        $this->actingAsVerified($actor)->get($role)->assertForbidden();
        $this->post($this->url, ['name' => 'Unauthorized'] + ($this->key)())->assertForbidden();
        $this->post($role.'/members', $this->add + ($this->key)())->assertForbidden();
        $this->post($role.'/grants', $this->grant + ($this->key)())->assertForbidden();
    }
    $teams = route('playground.teams.index', $this->org);
    $this->actingAsVerified($this->admin)->get($teams)->assertOk()->assertDontSee('Approver');
    $this->post($teams, ['name' => 'Approver'] + ($this->key)())->assertRedirect();
    $this->post($teams.'/'.$id.'/members', $this->add + ($this->key)())->assertNotFound();
    $this->post($teams.'/'.$id.'/grants', $this->grant + ($this->key)())->assertNotFound();
    $this->delete($teams.'/'.$id, ['confirm_remove' => 1] + ($this->key)())->assertNotFound();
    $this->assertDatabaseCount('team_members', 0);
    $this->assertDatabaseCount('team_grants', 0);
});

it('enforces SoD between teams and custom roles at assignment, grant and evaluation', function (): void {
    $this->actingAsVerified($this->owner);
    $rule = ['resource_id' => $this->resource->id, 'first_action' => 'read', 'second_action' => 'write', 'reason' => 'Independent duties'];
    $url = route('playground.duties.index', $this->org);
    $token = $this->post($url.'/preview', $rule)->viewData('preview');
    $this->post($url, $rule + ['preview' => $token] + ($this->key)())->assertRedirect();
    $a = $this->post(route('playground.teams.index', $this->org), ['name' => 'Operations'] + ($this->key)())->headers->get('Location');
    $b = ($this->create)('Payments');
    $this->post($a.'/members', $this->add + ($this->key)())->assertRedirect();
    $this->post($a.'/grants', ['action' => 'read'] + $this->grant + ($this->key)())->assertRedirect();
    $this->post($b.'/members', $this->add + ($this->key)())->assertRedirect();
    $this->post($b.'/grants', $this->grant + ($this->key)())->assertSessionHasErrors('duties');
    $this->delete($b.'/members/'.DB::table('team_members')->max('id'), ['confirm_remove' => 1] + ($this->key)())->assertRedirect();
    $this->post($b.'/grants', $this->grant + ($this->key)())->assertRedirect();
    $this->post($b.'/members', $this->add + ($this->key)())->assertSessionHasErrors('duties');
    $this->assertDatabaseCount('team_members', 1);
    $this->assertDatabaseCount('team_grants', 2);
    $this->assertDatabaseCount('audit_logs', 8);
    expect(($this->allows)($this->member, 'read'))->toBeTrue();
    $this->context->run($this->org->id, fn () => Policy::factory()->for($this->org)->for($this->resource)->create(['action' => 'write', 'starts_at' => now()->addHour()]));
    $this->travel(1)->hour();
    expect(($this->allows)($this->member, 'read'))->toBeFalse()->and(($this->allows)($this->member))->toBeFalse();
});

it('revokes one role grant in certification without affecting another assignee', function (): void {
    $this->actingAsVerified($this->owner);
    $role = ($this->create)();
    foreach ([$this->memberSeat, $this->peerSeat] as $seat) {
        $this->post($role.'/members', ['membership_id' => $seat->id] + ($this->key)())->assertRedirect();
    }
    $this->post($role.'/grants', ['action' => 'file.export'] + $this->grant + ($this->key)())->assertRedirect();
    $url = route('playground.reviews.index', $this->org);
    $this->post($url, ['name' => 'Monthly', 'due_on' => today()->addWeek()->toDateString()] + ($this->key)())->assertRedirect();
    $row = DB::table('review_items')->where('user_id', $this->member->id)->sole();
    $target = $url.'/'.$row->campaign_id.'/items/'.$row->id;
    $token = $this->get($target)->assertSee('Finance')->viewData('preview');
    $this->post($target, ['preview' => $token, 'decision' => 'revoke', 'justification' => 'Assignment ended'] + ($this->key)())->assertRedirect();
    expect(($this->allows)($this->member, 'file.export'))->toBeFalse()->and(($this->allows)($this->peer, 'file.export'))->toBeTrue();
    $this->assertDatabaseCount('team_members', 2);
    $this->get($url.'/'.$row->campaign_id)->assertSee('Custom role · Finance');
});
