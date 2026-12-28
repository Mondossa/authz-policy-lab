<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Models\Invitation;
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
    $this->freezeSecond();
    $this->org = Organization::factory()->create();
    $this->context = app(OrganizationContext::class);
    $this->context->run($this->org->id, function (): void {
        foreach (['owner' => OrganizationRole::OrgOwner, 'member' => OrganizationRole::Member, 'peer' => OrganizationRole::Member, 'auditor' => OrganizationRole::Auditor, 'viewer' => OrganizationRole::Viewer] as $key => $role) {
            $this->$key = User::factory()->create();
            Membership::factory()->for($this->org)->for($this->$key)->create(['role' => $role]);
        }
        $this->resource = Resource::factory()->for($this->org)->create(['name' => 'Shared brief']);
    });
    $this->inbox = route('notifications.index');
    $this->summary = route('notifications.summary');
    $this->address = [$this->org, $this->resource];
    $this->submit = function (): int {
        $fields = ['action' => 'write', 'hours' => 1, 'justification' => 'Confidential rationale', 'idempotency_key' => (string) Str::uuid()];
        $this->actingAs($this->member, 'web')->post(route('playground.access.store', $this->address), $fields)->assertRedirect();
        $this->post(route('playground.access.store', $this->address), $fields)->assertRedirect();

        return DB::table('access_requests')->where('organization_id', $this->org->id)->sole()->id;
    };
});

it('notifies only owners and the requester and signals expiry at the exact deadline', function (): void {
    $id = ($this->submit)();
    $this->actingAsVerified($this->owner)->get($this->inbox)->assertOk()->assertSee('Review request')->assertDontSee('Confidential rationale');
    $this->getJson($this->summary)->assertJsonPath('unread', 1);
    $fields = ['idempotency_key' => (string) Str::uuid()];
    $url = route('playground.access.approve', [$this->org, $id]);
    $this->post($url, $fields)->assertRedirect();
    $this->post($url, $fields)->assertRedirect();
    $this->actingAs($this->peer, 'web')->getJson($this->summary)->assertJsonPath('unread', 0);
    $this->actingAs($this->auditor, 'web')->getJson($this->summary)->assertJsonPath('unread', 0);
    $this->actingAs($this->member, 'web')->get($this->inbox)->assertSee('Write access approved')->assertDontSee('expired');
    $this->travel(3599)->seconds();
    $revision = $this->getJson($this->summary)->assertJsonPath('unread', 1)->json('revision');
    $this->travel(1)->second();
    $this->get(route('notifications.live', ['since' => $revision]))->assertStreamedContent("event: update\ndata: changed\n\n");
    $this->getJson($this->summary)->assertJsonPath('unread', 2);
    $this->get($this->inbox)->assertSee('Temporary write access expired for Shared brief');
    $this->assertDatabaseCount('inbox_items', 3);
});

it('keeps rejection notices private and read receipts idempotent', function (): void {
    $id = ($this->submit)();
    $this->actingAsVerified($this->owner)->post(route('playground.access.reject', [$this->org, $id]), ['idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $notice = DB::table('inbox_items')->where('kind', 'rejected')->sole();
    $read = route('notifications.read', $notice->id);
    $this->actingAs($this->peer, 'web')->post($read)->assertNotFound();
    $page = $this->actingAs($this->member, 'web')->get($this->inbox)->assertSee('Write access rejected');
    $key = $page->viewData('items')->first()->read_key;
    $this->postJson($read, [], ['Idempotency-Key' => 'invalid'])->assertUnprocessable();
    $this->postJson($read, [], ['Idempotency-Key' => $key])->assertNoContent();
    $this->post($read, ['idempotency_key' => $key])->assertRedirect();
    $this->travel(2)->hours();
    $this->getJson($this->summary)->assertJsonPath('unread', 0);
    $this->assertDatabaseMissing('inbox_items', ['kind' => 'expired']);
});

it('targets pending invites by account, removes revoked invites and welcomes a new account', function (): void {
    $recipient = User::factory()->create();
    $this->actingAsVerified($this->owner)->post(route('playground.memberships.invite', $this->org), [
        'email' => $recipient->email, 'role' => 'member', 'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect();
    $invite = DB::table('invitations')->sole();
    $this->actingAs($this->peer, 'web')->getJson($this->summary)->assertJsonPath('unread', 0);
    $this->actingAs($recipient, 'web')->get($this->inbox)->assertSee('You were invited')->assertSee($this->org->name)->assertDontSee('signature=');
    $this->actingAsVerified($this->owner)->delete(route('playground.memberships.revokeInvitation', [$this->org, $invite->id]), ['idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $this->actingAs($recipient, 'web')->getJson($this->summary)->assertJsonPath('unread', 0);
    $this->actingAsVerified($this->owner)->post(route('playground.memberships.invite', $this->org), [
        'email' => 'newbie@example.test', 'role' => 'viewer', 'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect();
    $url = $this->context->run($this->org->id, static fn () => Invitation::query()->sole()->acceptanceUrl());
    $this->post(route('logout'));
    $this->post($url, ['name' => 'New viewer', 'password' => 'test-only-password', 'password_confirmation' => 'test-only-password', 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $this->get($this->inbox)->assertSee('Invitation accepted');
});

it('delivers policy changes to affected roles and auditors and removes visibility on revocation', function (): void {
    $fields = ['action' => 'write', 'role' => 'member', 'effect' => 'allow', 'idempotency_key' => (string) Str::uuid()];
    $this->actingAsVerified($this->owner)->post(route('playground.policies.store', $this->address), $fields)->assertRedirect();
    $this->post(route('playground.policies.store', $this->address), $fields)->assertRedirect();
    $this->actingAs($this->viewer, 'web')->getJson($this->summary)->assertJsonPath('unread', 0);
    $this->actingAs($this->auditor, 'web')->get($this->inbox)->assertSee('Policy created for Shared brief');
    $this->actingAs($this->member, 'web')->getJson($this->summary)->assertJsonPath('unread', 1);
    $membership = DB::table('memberships')->where('user_id', $this->member->id)->sole();
    $this->actingAsVerified($this->owner)->delete(route('playground.memberships.destroy', [$this->org, $membership->id]), ['confirm_revoke' => '1', 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $this->actingAs($this->member, 'web')->getJson($this->summary)->assertJsonPath('unread', 0);
});

it('hides scheduled expiry after cancellation and requires authentication on every endpoint', function (): void {
    $this->getJson($this->summary)->assertUnauthorized();
    $this->getJson(route('notifications.live'))->assertUnauthorized();
    $this->get($this->inbox)->assertRedirect(route('login'));
    $id = ($this->submit)();
    $this->actingAsVerified($this->owner)->post(route('playground.access.approve', [$this->org, $id]), ['idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $this->delete(route('playground.resources.destroy', $this->address), ['confirm_delete' => '1', 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $this->travel(2)->hours();
    $this->actingAs($this->member, 'web')->get($this->inbox)->assertDontSee('access expired');
});

it('keeps the inbox behind required enrollment and does not publish rolled-back events', function (): void {
    $this->actingAs($this->owner, 'web')->get($this->inbox)->assertRedirect(route('two-factor.settings'));
    $this->get(route('notifications.live'))->assertRedirect(route('two-factor.settings'));
    DB::beginTransaction();
    try {
        ($this->submit)();
        $this->assertDatabaseCount('inbox_items', 1);
    } finally {
        DB::rollBack();
    }
    $this->assertDatabaseCount('inbox_items', 0);
});
