<?php

declare(strict_types=1);

use App\Actions\AuditTrail;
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

    $this->url = route('playground.security', $this->org);
});

it('restricts findings to authorized people within one organization', function (): void {
    $this->get($this->url)->assertRedirect();
    foreach ([$this->viewer, $this->member] as $actor) {
        $this->actingAs($actor, 'web')->get($this->url)->assertForbidden();
    }
    $other = Organization::factory()->create();
    $this->context->run($other->id, function () use ($other): void {
        $foreign = Resource::factory()->for($other)->create(['name' => 'Foreign record']);
        Membership::factory()->for($other)->create(['role' => OrganizationRole::Viewer]);
        Policy::factory()->for($other)->for($foreign)->create(['role' => OrganizationRole::Viewer, 'action' => 'write']);
        foreach (range(1, 3) as $i) {
            app(AuditTrail::class)->append($other->id, OrganizationRole::OrgAdmin, 'policies.update', 9876);
        }
    });
    foreach ([$this->owner, $this->admin, $this->auditor] as $actor) {
        $this->actingAsVerified($actor)->get(route('playground.organization', $this->org))->assertSee($this->url);
        $response = $this->get($this->url)->assertOk()->assertSee('No matching findings.')->assertDontSee('Foreign record')->assertDontSee('Policy #9876');
        expect(array_sum($response->viewData('totals')))->toBe(0)->and($response->headers->get('Cache-Control'))->toContain('no-store');
        $this->get(route('playground.security', $other))->assertNotFound();
    }
    $this->assertDatabaseCount('audit_logs', 3);
});

it('excludes expired grants and explicit denials from excessive access', function (): void {
    $this->context->run($this->org->id, function (): void {
        Policy::factory()->for($this->org)->for($this->resource)->create(['action' => 'write', 'role' => OrganizationRole::Viewer]);
        Policy::factory()->for($this->org)->for($this->resource)->create(['action' => 'write']);
        AccessRequest::factory()->create(['membership_id' => $this->memberSeat->id, 'resource_id' => $this->resource->id, 'decision' => 'approved', 'decided_at' => now(), 'expires_at' => now()->addHour()]);
        foreach (Resource::factory()->count(2)->for($this->org)->create() as $resource) {
            Policy::factory()->for($this->org)->for($resource)->create(['action' => 'write']);
        }
    });
    $response = $this->actingAsVerified($this->admin)->get($this->url)->assertOk()->assertSee('Viewer Person')->assertSee('Multiple active grants')->assertSee('Write access to all 3 resources')->assertSee('Inspect permissions');
    expect($response->viewData('totals')['access'])->toBe(4);
    $this->travel(1)->hour();
    $this->context->run($this->org->id, fn () => Policy::factory()->for($this->org)->for($this->resource)->create(['effect' => PolicyEffect::Deny, 'role' => OrganizationRole::Viewer, 'action' => 'write']));
    $response = $this->get($this->url)->assertDontSee('Viewer Person')->assertDontSee('Multiple active grants');
    expect($response->viewData('totals')['access'])->toBe(2);
});

it('counts one blocked duty pair and follows expiry', function (): void {
    $this->actingAsVerified($this->owner);
    $rule = ['resource_id' => $this->resource->id, 'first_action' => 'issue', 'second_action' => 'write', 'reason' => 'Independent check'];
    $url = route('playground.duties.index', $this->org);
    $token = $this->post($url.'/preview', $rule)->viewData('preview');
    $this->post($url, $rule + ['preview' => $token, 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $this->context->run($this->org->id, function (): void {
        foreach (['issue', 'write'] as $action) {
            Policy::factory()->for($this->org)->for($this->resource)->create(['action' => $action, 'role' => OrganizationRole::Viewer, 'ends_at' => now()->addHour()]);
        }
    });
    $response = $this->actingAsVerified($this->auditor)->get($this->url)->assertOk()->assertSee('issue + write')->assertSee('Independent check')->assertDontSee('Inspect permissions');
    expect($response->viewData('totals'))->toMatchArray(['access' => 0, 'duties' => 1]);
    $this->travel(1)->hour();
    expect($this->get($this->url)->viewData('totals')['duties'])->toBe(0);
});

it('shows 24 hours of repeated edits and rejected requests without exposing private notes', function (): void {
    $this->context->run($this->org->id, function (): void {
        foreach (range(1, 3) as $i) {
            app(AuditTrail::class)->append($this->org->id, OrganizationRole::OrgAdmin, 'policies.update', 123);
            AccessRequest::factory()->create(['membership_id' => $this->memberSeat->id, 'resource_id' => $this->resource->id, 'decision' => 'rejected', 'decided_at' => now(), 'justification' => 'Sensitive justification']);
        }
    });
    $response = $this->actingAsVerified($this->admin)->get($this->url)->assertOk()->assertSee('Policy #123')->assertSee('3 rejected requests')->assertDontSee('Sensitive justification')->assertDontSee('Review requests');
    expect($response->viewData('totals')['activity'])->toBe(2);
    $this->travel(24)->hours();
    expect($this->get($this->url)->viewData('totals')['activity'])->toBe(2);
    $this->travel(1)->second();
    expect($this->get($this->url)->viewData('totals')['activity'])->toBe(0);
});

it('reports overdue unresolved campaigns without extending admin privileges', function (): void {
    $this->context->run($this->org->id, fn () => Policy::factory()->for($this->org)->for($this->resource)->create(['owner_only' => true]));
    $this->actingAsVerified($this->owner)->post(route('playground.reviews.store', $this->org), ['name' => 'Quarterly evidence', 'due_on' => today()->toDateString(), 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $row = DB::table('review_items')->sole();
    $campaign = route('playground.reviews.show', [$this->org, $row->campaign_id]);
    $target = $campaign.'/items/'.$row->id;
    $this->post($target, ['decision' => 'flag', 'justification' => 'Check role', 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $this->get($this->url)->assertDontSee('Quarterly evidence');
    $this->travel(1)->day();
    $this->actingAsVerified($this->admin)->get($this->url)->assertSee('Quarterly evidence')->assertDontSee($campaign);
    $this->get($campaign)->assertForbidden();
    $this->actingAsVerified($this->auditor)->get($this->url)->assertSee($campaign)->assertSee('1 of 1 unresolved');
    $this->actingAsVerified($this->owner)->post($target, ['decision' => 'retain', 'justification' => 'Role verified', 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $this->get($this->url)->assertDontSee('Quarterly evidence');
});

it('shows team and custom role evidence across resource batches and pages', function (): void {
    $this->actingAsVerified($this->owner);
    $resources = $this->context->run($this->org->id, fn () => Resource::factory()->count(13)->for($this->org)->create());
    foreach (['teams' => 'Treasury', 'roles' => 'Signer'] as $type => $name) {
        $target = $this->post(route('playground.'.$type.'.store', $this->org), ['name' => $name, 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->headers->get('Location');
        $this->post($target.'/members', ['membership_id' => $this->memberSeat->id, 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
        foreach ($resources as $resource) {
            $this->post($target.'/grants', ['resource_id' => $resource->id, 'action' => 'payment.sign', 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
        }
    }
    $response = $this->get($this->url.'?access=2')->assertOk()->assertSee('Team Treasury')->assertSee('Custom role Signer')->assertSee('payment.sign');
    expect($response->viewData('totals')['access'])->toBe(13)->and($response->viewData('sections')['access']->count())->toBe(3);
});
