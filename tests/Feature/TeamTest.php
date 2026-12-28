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

    $this->url = route('playground.teams.index', $this->org);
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

it('combines team sources, revokes each independently and respects explicit denials', function (): void {
    $this->actingAsVerified($this->admin)->get($this->url)->assertOk();
    $finance = ($this->create)();
    $ops = ($this->create)('Operations');
    foreach ([$finance, $ops] as $team) {
        $this->post($team.'/members', $this->add + ($this->key)())->assertRedirect($team);
        $this->post($team.'/grants', $this->grant + ($this->key)())->assertRedirect($team);
        $this->get($team)->assertOk()->assertSee('Member Person')->assertSee('Project brief');
    }
    $this->assertDatabaseCount('audit_logs', 6);
    expect(($this->allows)($this->member))->toBeTrue()->and(($this->allows)($this->peer))->toBeFalse();
    $matrix = route('playground.permissions.index', $this->org);
    $this->get($matrix)->assertSee('Inherited from Finance')->assertSee('Inherited from Operations');
    $this->delete($finance.'/members/'.DB::table('team_members')->min('id'), ['confirm_remove' => 1] + ($this->key)())->assertRedirect();
    expect(($this->allows)($this->member))->toBeTrue();
    $this->context->run($this->org->id, fn () => Policy::factory()->for($this->org)->for($this->resource)->create(['effect' => PolicyEffect::Deny, 'action' => 'write']));
    expect(($this->allows)($this->member))->toBeFalse();
    $this->get($matrix)->assertSee('Blocked team grant from Operations')->assertSee('Explicit deny');
    $this->delete($ops.'/grants/'.DB::table('team_grants')->max('id'), ['confirm_remove' => 1] + ($this->key)())->assertRedirect();
    $this->delete($finance, ['confirm_remove' => 1] + ($this->key)())->assertRedirect();
    $this->assertDatabaseCount('team_grants', 0);
    $this->assertDatabaseCount('memberships', 6);
});

it('rolls back SoD conflicts on joining or granting and blocks scheduled overlaps', function (): void {
    $this->actingAsVerified($this->owner);
    $rule = ['resource_id' => $this->resource->id, 'first_action' => 'read', 'second_action' => 'write', 'reason' => 'Independent duties'];
    $url = route('playground.duties.index', $this->org);
    $token = $this->post($url.'/preview', $rule)->viewData('preview');
    $this->post($url, $rule + ['preview' => $token] + ($this->key)())->assertRedirect();
    $a = ($this->create)();
    $b = ($this->create)('Payments');
    $this->post($a.'/members', $this->add + ($this->key)())->assertRedirect();
    $this->post($a.'/grants', ['action' => 'read'] + $this->grant + ($this->key)())->assertRedirect();
    $this->post($a.'/grants', $this->grant + ($this->key)())->assertSessionHasErrors('duties');
    $this->post($b.'/grants', $this->grant + ($this->key)())->assertRedirect();
    $this->post($b.'/members', $this->add + ($this->key)())->assertSessionHasErrors('duties');
    $this->assertDatabaseCount('team_members', 1);
    $this->assertDatabaseCount('team_grants', 2);
    $this->assertDatabaseCount('audit_logs', 6);
    expect(($this->allows)($this->member, 'read'))->toBeTrue();
    $this->context->run($this->org->id, fn () => Policy::factory()->for($this->org)->for($this->resource)->create(['action' => 'write', 'starts_at' => now()->addHour()]));
    $this->travel(1)->hour();
    expect(($this->allows)($this->member, 'read'))->toBeFalse()->and(($this->allows)($this->member))->toBeFalse();
});

it('scopes teams and membership references and never grants management to ordinary people', function (): void {
    $this->actingAsVerified($this->owner);
    $team = ($this->create)();
    $other = Organization::factory()->create();
    [$seat,$resource] = $this->context->run($other->id, fn () => [Membership::factory()->for($other)->for($this->owner)->create(['role' => OrganizationRole::OrgOwner]), Resource::factory()->for($other)->create()]);
    $this->post($team.'/members', ['membership_id' => $seat->id] + ($this->key)())->assertNotFound();
    $this->post($team.'/grants', ['resource_id' => $resource->id] + $this->grant + ($this->key)())->assertNotFound();
    $this->get(route('playground.teams.show', [$other, DB::table('teams')->sole()->id]))->assertNotFound();
    foreach ([$this->member, $this->viewer, $this->auditor] as $actor) {
        $this->actingAs($actor, 'web')->get($team)->assertForbidden();
        $this->post($team.'/members', $this->add + ($this->key)())->assertForbidden();
        $this->post($team.'/grants', $this->grant + ($this->key)())->assertForbidden();
    }
    $this->assertDatabaseCount('team_members', 0);
    $this->assertDatabaseCount('team_grants', 0);
});

it('certifies custom inherited permissions without revoking teammates', function (): void {
    $this->actingAsVerified($this->owner);
    $team = ($this->create)();
    foreach ([$this->memberSeat, $this->peerSeat] as $seat) {
        $this->post($team.'/members', ['membership_id' => $seat->id] + ($this->key)())->assertRedirect();
    }
    $this->post($team.'/grants', ['action' => 'file.export'] + $this->grant + ($this->key)())->assertRedirect();
    $url = route('playground.reviews.index', $this->org);
    $this->post($url, ['name' => 'Monthly', 'due_on' => today()->addWeek()->toDateString()] + ($this->key)())->assertRedirect();
    $row = DB::table('review_items')->where('user_id', $this->member->id)->sole();
    $target = $url.'/'.$row->campaign_id.'/items/'.$row->id;
    $token = $this->get($target)->assertSee('Finance')->viewData('preview');
    $this->post($target, ['preview' => $token, 'decision' => 'revoke', 'justification' => 'Assignment ended'] + ($this->key)())->assertRedirect();
    expect(($this->allows)($this->member, 'file.export'))->toBeFalse()->and(($this->allows)($this->peer, 'file.export'))->toBeTrue();
    $this->assertDatabaseCount('team_members', 2);
    $this->get($url.'/'.$row->campaign_id)->assertSee('Inherited from Finance');
});
