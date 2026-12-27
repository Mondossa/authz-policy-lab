<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Enums\PolicyEffect;
use App\Jobs\SendAccessRequestUpdate;
use App\Models\AccessRequest;
use App\Models\ApplicationClient;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

uses(getenv('AUTHZ_POSTGRES_TEST') === '1' ? DatabaseTransactions::class : RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    $this->freezeSecond();
    $this->org = Organization::factory()->create();
    $this->context = app(OrganizationContext::class);
    $this->context->run($this->org->id, function (): void {
        foreach (['owner' => OrganizationRole::OrgOwner, 'member' => OrganizationRole::Member, 'peer' => OrganizationRole::Member, 'viewer' => OrganizationRole::Viewer, 'admin' => OrganizationRole::OrgAdmin, 'auditor' => OrganizationRole::Auditor] as $key => $role) {
            $this->$key = User::factory()->create();
            Membership::factory()->for($this->org)->for($this->$key)->create(['role' => $role]);
        }
        $this->resource = Resource::factory()->for($this->org)->create();
    });
    $this->address = [$this->org, $this->resource];
    $this->page = route('playground.resource', $this->address);
    $this->store = route('playground.access.store', $this->address);
    $this->history = route('playground.access.index', $this->org);
    $this->fields = ['idempotency_key' => (string) Str::uuid(), 'action' => 'write', 'hours' => 2, 'justification' => 'Fix the quarterly report'];
    $this->review = ['idempotency_key' => (string) Str::uuid(), 'review_note' => 'Quarterly review'];
    $this->submit = function (): int {
        $this->actingAs($this->member, 'web')->post($this->store, $this->fields)->assertRedirect($this->history);
        $id = DB::table('access_requests')->where('organization_id', $this->org->id)->sole()->id;
        $this->approve = route('playground.access.approve', [$this->org, $id]);
        $this->reject = route('playground.access.reject', [$this->org, $id]);

        return $id;
    };
});

it('grants one member one action starting at approval until the exact expiry in the dashboard and backend', function (): void {
    $this->actingAs($this->member, 'web')->get($this->page)->assertSee('Request temporary access')->assertSee('Write denied');
    $id = ($this->submit)();
    $this->post($this->store, $this->fields)->assertRedirect();
    $this->post($this->store, ['hours' => 4] + $this->fields)->assertUnprocessable();
    $this->post($this->store, ['idempotency_key' => (string) Str::uuid()] + $this->fields)->assertSessionHasErrors('action');
    $this->get($this->page)->assertSee('Write denied');
    (new SendAccessRequestUpdate($this->org->id, $id, true))->handle($this->context);
    $this->travel(3)->hours();
    $this->actingAsVerified($this->owner)->get($this->history)->assertOk()->assertSee('Approve for 2 hours');
    $this->post($this->approve, $this->review)->assertRedirect();
    $this->post($this->approve, $this->review)->assertRedirect();
    $this->post($this->reject, $this->review)->assertConflict();
    (new SendAccessRequestUpdate($this->org->id, $id, false))->handle($this->context);
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(2);
    expect($messages->first()->getOriginalMessage()->getTo()[0]->getAddress())->toBe($this->owner->email);
    expect($messages->last()->getOriginalMessage()->getTo()[0]->getAddress())->toBe($this->member->email);
    $this->actingAs($this->peer, 'web')->get($this->history)->assertDontSee('Fix the quarterly report');
    $this->get($this->page)->assertSee('Write denied');
    $this->actingAs($this->member, 'web')->get($this->page)->assertSee('Write allowed')->assertSee('Read denied');
    $client = ApplicationClient::factory()->for($this->org)->create();
    $token = $client->createToken('backend', [ApplicationClient::AUTHORIZE_ABILITY])->plainTextToken;
    $check = function (User $user, bool $allowed) use ($token): void {
        Auth::forgetGuards();
        $this->postJson(route('api.v1.organizations.resources.authorize', $this->address, absolute: false), ['subject_id' => $user->id, 'action' => 'write'], ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonPath('data.allowed', $allowed);
    };
    $this->travel(7199)->seconds();
    $check($this->member, true);
    $check($this->viewer, false);
    $this->travel(1)->second();
    $check($this->member, false);
    $this->actingAs($this->member, 'web')->get($this->page)->assertSee('Write denied');
    $this->actingAs($this->auditor, 'web')->get($this->history)->assertOk()->assertSee('Expired')->assertSee('Approved')->assertSee('Quarterly review')->assertSee('Fix the quarterly report')->assertSee($this->owner->name)->assertDontSee('Reject request');
    expect(DB::table('audit_logs')->orderBy('sequence')->pluck('action')->all())->toBe(['playground.access.store', 'playground.access.approve']);
    $this->actingAs($this->member, 'web')->post($this->store, ['idempotency_key' => (string) Str::uuid()] + $this->fields)->assertRedirect();
});

it('limits submission and review by role and preserves a rejection without granting access', function (): void {
    ($this->submit)();
    foreach ([$this->admin, $this->owner, $this->viewer, $this->auditor] as $actor) {
        $this->actingAsVerified($actor)->post($this->store, $this->fields)->assertForbidden();
    }
    foreach ([$this->member, $this->admin, $this->viewer, $this->auditor] as $actor) {
        $this->actingAsVerified($actor)->post($this->approve, $this->review)->assertForbidden();
        $this->post($this->reject, $this->review)->assertForbidden();
    }
    $this->actingAs($this->viewer, 'web')->get($this->history)->assertForbidden();
    $this->actingAsVerified($this->owner)->post($this->reject, $this->review)->assertRedirect();
    $this->post($this->approve, $this->review)->assertConflict();
    $this->actingAs($this->member, 'web')->get($this->page)->assertSee('Write denied');
    $this->get($this->history)->assertSee('Rejected')->assertSee('Quarterly review');
    $this->actingAs($this->auditor, 'web')->get($this->history)->assertSee('Rejected');
    $this->assertDatabaseHas('audit_logs', ['action' => 'playground.access.reject']);
});

it('rejects invalid requests and isolates foreign targets and histories', function (): void {
    $other = Organization::factory()->create();
    $foreign = $this->context->run($other->id, static fn () => AccessRequest::factory()->create(['justification' => 'Other tenant secret']));
    $this->actingAs($this->member, 'web')->post($this->store, ['action' => 'admin', 'hours' => 169, 'justification' => ''] + $this->fields)->assertSessionHasErrors(['hours', 'action', 'justification']);
    $this->post(route('playground.access.store', [$this->org, $foreign->resource_id]), $this->fields)->assertNotFound();
    $this->actingAsVerified($this->owner)->post(route('playground.access.approve', [$this->org, $foreign]), $this->review)->assertNotFound();
    $this->actingAs($this->auditor, 'web')->get($this->history)->assertDontSee('Other tenant secret');
    $this->get(route('playground.access.index', $other))->assertNotFound();
});

it('preserves deny precedence both at approval and after an approval', function (): void {
    ($this->submit)();
    $deny = $this->context->run($this->org->id, fn () => Policy::factory()->for($this->org)->for($this->resource)->create(['effect' => PolicyEffect::Deny, 'action' => 'write']));
    $this->actingAsVerified($this->owner)->post($this->approve, $this->review)->assertSessionHasErrors('decision');
    $this->context->run($this->org->id, fn () => $deny->update(['starts_at' => now()->addHour()]));
    $this->post($this->approve, $this->review)->assertRedirect();
    $this->actingAs($this->member, 'web')->get($this->page)->assertSee('Write allowed');
    $this->travel(1)->hour();
    $this->get($this->page)->assertSee('Write denied');
});

it('never revives a temporary grant after a role change', function (): void {
    ($this->submit)();
    $this->actingAsVerified($this->owner)->post($this->approve, $this->review)->assertRedirect();
    $id = DB::table('memberships')->where('user_id', $this->member->id)->value('id');
    foreach (['viewer', 'member'] as $role) {
        $this->put(route('playground.memberships.update', [$this->org, $id]), ['role' => $role, 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
    }
    $this->actingAs($this->member, 'web')->get($this->page)->assertSee('Write denied');
    $this->actingAs($this->auditor, 'web')->get($this->history)->assertSee('Cancelled')->assertSee('Role changed')->assertSee('Approved');
});

it('keeps the request history when membership or resource removal closes a pending request', function (string $removal): void {
    ($this->submit)();
    $this->actingAsVerified($this->owner);
    if ($removal === 'Membership revoked') {
        $id = DB::table('memberships')->where('user_id', $this->member->id)->value('id');
        $this->delete(route('playground.memberships.destroy', [$this->org, $id]), [
            'confirm_revoke' => '1', 'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect();
    } else {
        $this->delete(route('playground.resources.destroy', $this->address), [
            'confirm_delete' => '1', 'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect();
    }
    $this->post($this->approve, $this->review)->assertConflict();
    $this->actingAs($this->auditor, 'web')->get($this->history)
        ->assertSee('Cancelled')->assertSee($removal)->assertSee($this->resource->name)->assertSee('Fix the quarterly report');
})->with(['Membership revoked', 'Resource deleted']);

it('allows read requests without granting write or extending the grant to other resources', function (): void {
    $this->fields['action'] = 'read';
    ($this->submit)();
    $this->actingAsVerified($this->owner)->post($this->approve, $this->review)->assertRedirect();
    $this->actingAs($this->member, 'web')->get($this->page)->assertSee('Read allowed')->assertSee('Write denied');
    $other = $this->context->run($this->org->id, fn () => Resource::factory()->for($this->org)->create());
    $this->get(route('playground.resource', [$this->org, $other]))->assertSee('Read denied');
});
