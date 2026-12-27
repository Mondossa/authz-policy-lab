<?php

declare(strict_types=1);
use App\Enums\OrganizationRole;
use App\Jobs\SendInvitation;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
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
    $this->org = Organization::factory()->create();
    $this->owner = User::factory()->create();
    $this->admin = User::factory()->create();
    $this->context = app(OrganizationContext::class);
    $this->context->run($this->org->id, function (): void {
        Membership::factory()->for($this->org)->for($this->owner)->create(['role' => OrganizationRole::OrgOwner]);
        Membership::factory()->for($this->org)->for($this->admin)->create(['role' => OrganizationRole::OrgAdmin]);
    });
    $this->send = route('playground.memberships.invite', $this->org);
    $this->fields = ['email' => 'New@example.test', 'role' => 'viewer', 'idempotency_key' => (string) Str::uuid()];
    $this->signup = ['name' => 'New Member', 'password' => 'test-only-passphrase', 'password_confirmation' => 'test-only-passphrase', 'idempotency_key' => (string) Str::uuid()];
});

it('delivers one signed invitation and registers only the invited identity and role', function (): void {
    $this->actingAsVerified($this->owner)->post($this->send, $this->fields)->assertRedirect();
    $this->post($this->send, $this->fields)->assertRedirect();
    $this->post($this->send, ['role' => 'org_owner'] + $this->fields)->assertUnprocessable();
    $this->post($this->send, ['idempotency_key' => (string) Str::uuid()] + $this->fields)->assertSessionHasErrors('email');
    $this->get(route('playground.memberships.index', $this->org))->assertOk()->assertSee('new@example.test')->assertSee('Revoke invitation');
    expect(DB::table('jobs')->where('payload', 'like', '%SendInvitation%')->count())->toBe(1);
    $invite = $this->context->run($this->org->id, static fn () => Invitation::query()->sole());
    (new SendInvitation($this->org->id, $invite->id))->handle($this->context);
    $message = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($message->getTo()[0]->getAddress())->toBe('new@example.test');
    $url = Str::afterLast($message->getTextBody(), "\n");
    Auth::guard('web')->logout();
    $this->get($url.'x')->assertForbidden();
    $this->get($url)->assertOk()->assertSee('Create account and join');
    $this->post($url, ['password_confirmation' => 'wrong'] + $this->signup)->assertSessionHasErrors('password');
    $this->post($url, $this->signup + ['email' => 'other@example.test', 'role' => 'org_owner'])->assertRedirect(route('playground.index'));
    $user = User::query()->where('email', 'new@example.test')->sole();
    $this->assertAuthenticatedAs($user, 'web');
    $this->assertDatabaseHas('memberships', ['organization_id' => $this->org->id, 'user_id' => $user->id, 'role' => 'viewer']);
    $this->post($url, $this->signup)->assertRedirect();
    $this->get($url)->assertNotFound();
    expect(DB::table('audit_logs')->orderBy('sequence')->pluck('action')->all())->toBe(['playground.memberships.invite', 'playground.invitations.accept']);
});

it('restricts invitation management to local owners and invalidates revoked links and queued email', function (): void {
    $invite = $this->context->run($this->org->id, fn () => Invitation::factory()->for($this->org)->create());
    $other = Organization::factory()->create();
    $foreign = $this->context->run($other->id, fn () => Invitation::factory()->for($other)->create());
    $revoke = route('playground.memberships.revokeInvitation', [$this->org, $invite]);
    $key = ['idempotency_key' => (string) Str::uuid()];
    $this->actingAsVerified($this->admin)->post($this->send, $this->fields)->assertForbidden();
    $this->delete($revoke, $key)->assertForbidden();
    $this->actingAsVerified($this->owner)->delete(route('playground.memberships.revokeInvitation', [$this->org, $foreign]), $key)->assertNotFound();
    $this->delete($revoke, $key)->assertRedirect();
    $this->delete($revoke, $key)->assertRedirect();
    $this->assertDatabaseHas('invitations', ['id' => $foreign->id]);
    $this->assertDatabaseCount('audit_logs', 1);
    (new SendInvitation($this->org->id, $invite->id))->handle($this->context);
    expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toBeEmpty();
    Auth::guard('web')->logout();
    $this->post($invite->acceptanceUrl(), $this->signup)->assertNotFound();
    $this->assertDatabaseMissing('users', ['email' => $invite->email]);
});

it('requires the existing recipient to sign in and rejects another account', function (): void {
    $user = User::factory()->create();
    $invite = $this->context->run($this->org->id, fn () => Invitation::factory()->for($this->org)->create(['email' => $user->email]));
    $url = $invite->acceptanceUrl();
    $this->get($url)->assertRedirect(route('login'));
    $this->post($url, $this->signup)->assertSessionHasErrors('email');
    $this->actingAsVerified($this->admin)->post($url, $this->signup)->assertForbidden();
    $this->actingAs($user, 'web')->get($url)->assertOk()->assertSee('Accept invitation');
    $this->post($url, ['idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $this->assertDatabaseHas('memberships', ['organization_id' => $this->org->id, 'user_id' => $user->id, 'role' => 'member']);
    $this->assertDatabaseCount('users', 3);
});

it('expires links and prevents logging invitation credentials', function (): void {
    $invite = $this->context->run($this->org->id, fn () => Invitation::factory()->for($this->org)->create());
    $url = $invite->acceptanceUrl();
    $this->travel(8)->days();
    $this->post($url, $this->signup)->assertForbidden();
    config(['mail.default' => 'log']);
    $this->actingAsVerified($this->owner)->post($this->send, $this->fields)->assertSessionHasErrors('email');
    $this->assertDatabaseCount('jobs', 0);
});

it('retires a pending invitation when the owner directly adds the user', function (): void {
    $user = User::factory()->create();
    $invite = $this->context->run($this->org->id, fn () => Invitation::factory()->for($this->org)->create(['email' => $user->email]));
    $this->actingAsVerified($this->owner)->post(route('playground.memberships.store', $this->org), ['email' => $user->email] + $this->fields)->assertRedirect();
    $this->assertDatabaseMissing('invitations', ['id' => $invite->id]);
});
