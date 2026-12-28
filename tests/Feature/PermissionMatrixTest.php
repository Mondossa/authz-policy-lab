<?php

declare(strict_types=1);

use App\Actions\EvaluatePolicyAction;
use App\Enums\OrganizationRole;
use App\Enums\PolicyEffect;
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
    $this->url = route('playground.permissions.index', $this->org);
});

it('shows effective rights, blocked grants and exact expiry for each person', function (): void {
    $this->travelTo(today()->addHours(10));
    $this->context->run($this->org->id, function (): void {
        Policy::factory()->for($this->org)->for($this->resource)->create(['owner_only' => true, 'ends_at' => now()->addHours(2)]);
        AccessRequest::factory()->create(['membership_id' => $this->memberSeat->id, 'resource_id' => $this->resource->id, 'decision' => 'approved', 'decided_at' => now(), 'expires_at' => now()->addHour()]);
        Policy::factory()->for($this->org)->for($this->resource)->create(['action' => 'write', 'effect' => PolicyEffect::Deny, 'starts_at' => now()->addMinutes(30), 'ends_at' => now()->addMinutes(45)]);
    });
    $this->actingAsVerified($this->owner);
    foreach ([0 => 'Temporary grant', 30 => 'Blocked grant expires', 45 => 'Temporary grant', 60 => 'Grant expired'] as $minutes => $label) {
        $this->travelTo(today()->addHours(10)->addMinutes($minutes));
        $response = $this->get($this->url)->assertOk()->assertSee($label)->assertSee('Role policy')->assertSee('Ends '.today()->addHours(12)->toDateTimeString())->assertSee('11:00:00');
        if ($minutes === 30) {
            $response->assertSee('Explicit deny');
        }
        $rows = $response->viewData('rows');
        $this->context->run($this->org->id, function () use ($rows, $minutes): void {
            foreach (['member', 'peer', 'viewer'] as $key) {
                $cells = $rows[$this->{$key.'Seat'}->id][$this->resource->id];
                expect($cells['read']['allowed'])->toBe($key === 'member')
                    ->and($cells['write']['allowed'])->toBe($key === 'member' && in_array($minutes, [0, 45], true))
                    ->and($cells['write']['allowed'])->toBe(app(EvaluatePolicyAction::class)->handle($this->$key, $this->resource, 'write'));
            }
        });
    }
});

it('restricts the matrix to local owners and admins', function (): void {
    $other = Organization::factory()->create();
    $foreign = $this->context->run($other->id, function () use ($other): Resource {
        $resource = Resource::factory()->for($other)->create(['name' => 'Private ledger']);
        Policy::factory()->for($other)->for($resource)->create(['action' => 'secret.export']);

        return $resource;
    });
    foreach ([$this->member, $this->viewer, $this->auditor] as $actor) {
        $this->actingAs($actor, 'web')->get($this->url)->assertForbidden();
    }
    foreach ([$this->admin, $this->owner] as $actor) {
        $this->actingAsVerified($actor)->get($this->url)->assertOk()->assertSee('Member Person')->assertDontSee($this->member->email)->assertDontSee('Private ledger')->assertDontSee('secret.export');
        $this->get($this->url.'?resource_id='.$foreign->id)->assertNotFound();
        $this->get(route('playground.permissions.index', $other))->assertNotFound();
    }
});

it('filters people and custom actions and batches both pagination axes', function (): void {
    $this->context->run($this->org->id, function (): void {
        Policy::factory()->for($this->org)->for($this->resource)->create(['action' => 'file.export']);
    });
    $this->actingAsVerified($this->admin)->get($this->url.'?person=Member&role=member&resource=brief&action=file.export')->assertOk()->assertSee('Member Person')->assertDontSee('Peer Person')->assertSee('Role policy');
    $measure = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($this->url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $small = $measure();
    $this->context->run($this->org->id, function (): void {
        Membership::factory()->count(12)->for($this->org)->create(['role' => OrganizationRole::Member]);
        Resource::factory()->count(4)->for($this->org)->create();
    });
    expect($measure())->toBeLessThanOrEqual($small);
    $response = $this->get($this->url.'?people_page=2&resources_page=2')->assertOk();
    expect($response->viewData('members')->count())->toBe(3)->and($response->viewData('resources')->count())->toBe(2);
});
