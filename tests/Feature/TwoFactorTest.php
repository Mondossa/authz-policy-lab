<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

uses(getenv('AUTHZ_POSTGRES_TEST') === '1' ? DatabaseTransactions::class : RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    $this->user = User::factory()->create();
    $this->org = Organization::factory()->create();
    $this->credentials = ['email' => $this->user->email, 'password' => 'password'];
    $this->password = ['current_password' => 'password'];
    $this->membership = function (OrganizationRole $role): Membership {
        return app(OrganizationContext::class)->run($this->org->id, fn () => Membership::factory()->for($this->org)->for($this->user)->create(['role' => $role]));
    };
    $this->otp = static fn (string $secret): string => app(Google2FA::class)->oathTotp($secret, intdiv(now()->timestamp, 30));
    $this->enroll = function (): array {
        $this->post(route('two-factor.begin'), $this->password)->assertRedirect(route('two-factor.settings'));
        $setup = $this->get(route('two-factor.settings'))->assertOk()->assertSee('data:image/svg+xml;base64,', false);
        $secret = $setup->viewData('pairing')['secret'];
        $code = ($this->otp)($secret);
        $result = $this->post(route('two-factor.confirm'), ['code' => $code])->assertOk()->assertSee('Save your recovery codes');
        $codes = $result->viewData('codes');
        expect($codes)->toHaveCount(10);
        expect($result->headers->get('Cache-Control'))->toContain('no-store');

        return [$secret, $code, $codes];
    };
});

it('requires setup for elevated roles, confirms the app and blocks password-only sign-in', function (OrganizationRole $role): void {
    ($this->membership)($role);
    $token = $this->user->createToken('before-enrollment')->plainTextToken;
    $this->getJson(route('api.v1.organizations.show', $this->org), ['Authorization' => 'Bearer '.$token])->assertForbidden();
    Auth::forgetGuards();
    $this->post(route('login.store'), $this->credentials)->assertRedirect(route('two-factor.settings'));
    $this->get(route('playground.index'))->assertRedirect(route('two-factor.settings'));
    $this->get(route('playground.organization', $this->org))->assertRedirect(route('two-factor.settings'));
    $this->get(route('two-factor.settings'))->assertSee('Required because');
    [$secret,$code,$codes] = ($this->enroll)();
    $raw = DB::table('users')->where('id', $this->user->id)->first();
    expect($raw->two_factor_secret)->not->toContain($secret);
    expect($raw->two_factor_recovery_hashes)->not->toContain($codes[0]);
    expect($this->user->fresh()->toArray())->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_hashes']);
    expect($this->user->tokens()->count())->toBe(0);
    $this->get(route('playground.organization', $this->org))->assertOk();
    $this->get(route('two-factor.settings'))->assertDontSee($secret)->assertDontSee($codes[0])->assertDontSee('Disable two-factor');
    $this->delete(route('two-factor.disable'), $this->password + ['code' => $codes[0]])->assertForbidden();
    $this->post(route('logout'));
    $this->post(route('login.store'), $this->credentials)->assertRedirect(route('two-factor.challenge'));
    $this->assertGuest('web');
    $this->get(route('two-factor.challenge'))->assertOk()->assertSee('Verify your sign-in');
    $this->get(route('playground.index'))->assertRedirect(route('login'));
    $this->post(route('two-factor.verify'), ['code' => $code])->assertSessionHasErrors('code')->assertSessionMissing('_old_input.code');
    $this->assertGuest('web');
    $this->travel(31)->seconds();
    $this->post(route('two-factor.verify'), ['code' => ($this->otp)($secret)])->assertRedirect();
    $this->assertAuthenticatedAs($this->user, 'web');
    $this->get(route('playground.index'))->assertOk();
})->with([OrganizationRole::OrgOwner, OrganizationRole::OrgAdmin]);

it('allows optional enrollment, consumes recovery codes once and replaces a lost authenticator', function (): void {
    ($this->membership)(OrganizationRole::Member);
    $this->post(route('login.store'), $this->credentials)->assertRedirect(route('playground.index'));
    $this->get(route('two-factor.settings'))->assertSee('Optional for your account');
    [$secret,,$codes] = ($this->enroll)();
    $this->post(route('logout'));
    $this->post(route('login.store'), $this->credentials)->assertRedirect(route('two-factor.challenge'));
    $this->post(route('two-factor.verify'), ['code' => $codes[0]])->assertRedirect(route('two-factor.settings'));
    $this->get(route('two-factor.settings'))->assertSee('9 recovery codes')->assertSee('Recovery code used');
    $this->post(route('logout'));
    $this->post(route('login.store'), $this->credentials);
    $this->post(route('two-factor.verify'), ['code' => $codes[0]])->assertSessionHasErrors('code');
    $this->assertGuest('web');
    $this->post(route('two-factor.verify'), ['code' => $codes[1]])->assertRedirect(route('two-factor.settings'));
    $this->travel(1)->minute();
    [$replacement] = ($this->enroll)();
    expect($replacement)->not->toBe($secret);
    $this->post(route('logout'));
    $this->post(route('login.store'), $this->credentials);
    $this->post(route('two-factor.verify'), ['code' => $codes[2]])->assertSessionHasErrors('code');
    $this->assertGuest('web');
});

it('requires fresh proof for regeneration and optional disablement', function (): void {
    $this->actingAs($this->user, 'web');
    [,,$codes] = ($this->enroll)();
    $this->post(route('two-factor.regenerate'), ['current_password' => 'wrong', 'code' => $codes[0]])->assertSessionHasErrors('current_password');
    $new = $this->post(route('two-factor.regenerate'), $this->password + ['code' => $codes[0]])->assertOk()->viewData('codes');
    $this->delete(route('two-factor.disable'), $this->password + ['code' => $codes[1]])->assertSessionHasErrors('code');
    $this->delete(route('two-factor.disable'), $this->password + ['code' => $new[0]])->assertRedirect();
    expect($this->user->fresh()->twoFactorEnabled())->toBeFalse();
    $this->post(route('logout'));
    $this->post(route('login.store'), $this->credentials)->assertRedirect(route('playground.index'));
});

it('enforces a promotion across organizations and rejects a stale session', function (): void {
    $other = Organization::factory()->create();
    app(OrganizationContext::class)->run($other->id, fn () => Membership::factory()->for($other)->for($this->user)->create());
    $this->actingAs($this->user, 'web')->get(route('playground.organization', $other))->assertOk();
    ($this->membership)(OrganizationRole::OrgAdmin);
    $this->get(route('playground.organization', $other))->assertRedirect(route('two-factor.settings'));
    ($this->enroll)();
    $this->withSession(['two_factor.proof' => 'stale'])->get(route('playground.index'))->assertRedirect(route('login'));
    $this->assertGuest('web');
});

it('requires setup after accepting an owner invitation', function (): void {
    $invite = app(OrganizationContext::class)->run($this->org->id, fn () => Invitation::factory()->for($this->org)->create(['role' => OrganizationRole::OrgOwner]));
    $this->post($invite->acceptanceUrl(), ['name' => 'Invited owner', 'password' => 'test-only-password', 'password_confirmation' => 'test-only-password', 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
    $this->get(route('playground.index'))->assertRedirect(route('two-factor.settings'));
});

it('expires login challenges and throttles attempts across sessions', function (): void {
    $this->actingAs($this->user, 'web');
    [,,$codes] = ($this->enroll)();
    $this->post(route('logout'));
    $this->post(route('login.store'), $this->credentials);
    $this->travel(5)->minutes();
    $this->post(route('two-factor.verify'), ['code' => $codes[0]])->assertRedirect(route('login'));
    $this->assertGuest('web');
    $this->travel(2)->minutes();
    $this->post(route('login.store'), $this->credentials);
    for ($i = 0; $i < 6; $i++) {
        $this->post(route('two-factor.verify'), ['code' => 'invalid'])->assertSessionHasErrors('code');
    }
    $this->post(route('login.store'), $this->credentials);
    $this->post(route('two-factor.verify'), ['code' => $codes[0]])->assertStatus(429);
    $this->assertGuest('web');
});
