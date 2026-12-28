<?php

declare(strict_types=1);

use App\Actions\EvaluatePolicyAction;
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

    $this->url = route('playground.reviews.index', $this->org);
    $this->fields = ['name' => 'Quarterly review', 'due_on' => today()->addWeek()->toDateString(), 'idempotency_key' => (string) Str::uuid()];
    $this->start = function (): void {
        $this->actingAsVerified($this->owner)->post($this->url, $this->fields)->assertRedirect($this->url);
        $this->campaign = DB::table('review_campaigns')->sole()->id;
        $this->show = route('playground.reviews.show', [$this->org, $this->campaign]);
        $this->target = DB::table('review_items')->where('user_id', $this->member->id)->sole()->id;
        $this->decision = $this->show.'/items/'.$this->target;
    };
    $this->note = ['justification' => 'Project completed', 'idempotency_key' => (string) Str::uuid()];
});

it('certifies a snapshot after resolving flags and revokes only the selected grants', function (): void {
    $this->context->run($this->org->id, function (): void {
        Policy::factory()->for($this->org)->for($this->resource)->create(['action' => 'write']);
        AccessRequest::factory()->create(['membership_id' => $this->memberSeat->id, 'resource_id' => $this->resource->id, 'decision' => 'approved', 'decided_at' => now(), 'expires_at' => now()->addHour()]);
    });
    ($this->start)();
    $this->post($this->url, $this->fields)->assertRedirect();
    $this->get($this->url)->assertOk()->assertSee('Quarterly review');
    $this->get($this->show)->assertOk()->assertSee('2 of 2 open');
    $preview = $this->get($this->decision)->assertOk()->assertSee('Cancel temporary')->assertSee('Exclude this membership')->viewData('preview');
    $this->post($this->decision, ['decision' => 'retain', 'idempotency_key' => (string) Str::uuid()])->assertSessionHasErrors('justification');
    $this->post($this->decision, ['decision' => 'revoke'] + $this->note)->assertSessionHasErrors('preview');
    $this->post($this->decision, ['decision' => 'flag', 'justification' => 'Needs investigation', 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $this->get($this->show)->assertSee('2 of 2 open');
    $this->post($this->decision, ['decision' => 'revoke', 'preview' => $preview] + $this->note)->assertConflict();
    $preview = $this->get($this->decision)->assertOk()->viewData('preview');
    $data = ['decision' => 'revoke', 'preview' => $preview] + $this->note;
    $this->post($this->decision, $data)->assertRedirect();
    $this->post($this->decision, $data)->assertRedirect();
    $this->post($this->decision, ['decision' => 'retain'] + $this->note)->assertStatus(422);
    $this->context->run($this->org->id, function (): void {
        $evaluator = app(EvaluatePolicyAction::class);
        expect($evaluator->handle($this->member, $this->resource, 'write'))->toBeFalse()
            ->and($evaluator->handle($this->peer, $this->resource, 'write'))->toBeTrue()
            ->and(AccessRequest::query()->sole()->status())->toBe('Cancelled');
    });
    $this->get(route('playground.permissions.index', $this->org))->assertOk()->assertSee('revoked in an access review');
    $peer = DB::table('review_items')->where('user_id', $this->peer->id)->sole();
    $this->post($this->show.'/items/'.$peer->id, ['decision' => 'retain', 'idempotency_key' => (string) Str::uuid()] + $this->note)->assertRedirect();
    $this->actingAs($this->auditor, 'web')->get($this->show)->assertOk()->assertSee('Certified')->assertSee('Needs investigation')->assertDontSee('Review impact');
    $this->get($this->show.'/report')->assertOk()->assertDownload()->assertJsonCount(3, 'events')->assertJsonCount(2, 'items')->assertJsonPath('state', 'Certified')->assertJsonPath('events.1.decision', 'revoke');
    $this->assertDatabaseCount('audit_logs', 4);
});

it('rejects stale reviews when temporary access expires', function (): void {
    $this->context->run($this->org->id, function (): void {
        AccessRequest::factory()->create(['membership_id' => $this->memberSeat->id, 'resource_id' => $this->resource->id, 'decision' => 'approved', 'decided_at' => now(), 'expires_at' => now()->addHour()]);
    });
    ($this->start)();
    $preview = $this->get($this->decision)->viewData('preview');
    $this->travel(1)->hour();
    $this->post($this->decision, ['decision' => 'revoke', 'preview' => $preview] + $this->note)->assertConflict();
    $this->get($this->decision)->assertSee('Access changed since capture');
    $this->post($this->decision, ['decision' => 'superseded'] + $this->note)->assertRedirect();
    $this->get($this->show)->assertSee('Closed with changes');
    $this->assertDatabaseCount('review_exclusions', 0);
});

it('isolates campaigns and reports and restricts decisions to owners', function (): void {
    $this->context->run($this->org->id, fn () => Policy::factory()->for($this->org)->for($this->resource)->create());
    ($this->start)();
    foreach ([$this->admin, $this->viewer, $this->member, $this->auditor] as $actor) {
        $this->actingAsVerified($actor)->post($this->url, $this->fields)->assertForbidden();
        $this->get($this->decision)->assertForbidden();
        $this->post($this->decision, ['decision' => 'retain'] + $this->note)->assertForbidden();
        if ($actor !== $this->auditor) {
            $this->get($this->show.'/report')->assertForbidden();
        }
    }
    $other = Organization::factory()->create();
    $this->context->run($other->id, fn () => Membership::factory()->for($other)->for($this->owner)->create(['role' => OrganizationRole::OrgOwner]));
    $base = route('playground.reviews.index', $other);
    $this->actingAsVerified($this->owner)->get($base)->assertOk()->assertDontSee('Quarterly review');
    $this->get($base.'/'.$this->campaign.'/report')->assertNotFound();
    $this->post($base.'/'.$this->campaign.'/items/'.$this->target, ['decision' => 'retain'] + $this->note)->assertNotFound();
    $this->assertDatabaseCount('review_events', 0);
});
