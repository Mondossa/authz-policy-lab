<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Database\Seeders\ResourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('the viewer dashboard keeps a bounded query count for a full page of resources', function () {
    $organization = Organization::factory()->create();
    $viewer = User::factory()->create();
    $context = app(OrganizationContext::class);
    $createResources = function (int $count) use ($context, $organization): void {
        $context->run($organization->id, function () use ($count, $organization): void {
            $resources = Resource::factory()->count($count)->for($organization)->create();
            foreach ($resources as $resource) {
                Policy::factory()->for($organization)->for($resource)->create(['role' => OrganizationRole::Viewer]);
            }
        });
    };
    $context->run($organization->id, fn () => Membership::factory()->for($organization)->for($viewer)
        ->create(['role' => OrganizationRole::Viewer]));
    $this->actingAs($viewer, 'web');
    $url = route('playground.organization', $organization);
    $measureQueries = function () use ($url): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->get($url)->assertOk();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };

    $createResources(1);
    $singleResourceQueries = $measureQueries();
    $createResources(14);
    expect($measureQueries())->toBe($singleResourceQueries)
        ->toBeLessThanOrEqual(10);
});

test('viewers can open readable resources and see clear read and write decisions', function () {
    $this->artisan('db:seed')
        ->expectsQuestion('Choose a shared local demo password (12–72 bytes)', 'synthetic-demo-password')
        ->assertSuccessful();

    $viewer = User::query()->where('email', 'viewer@policy-lab.test')->sole();
    $organization = $viewer->organizations()->sole();
    $resources = app(OrganizationContext::class)->run($organization->id,
        fn () => $organization->resources()->get()->keyBy('name'));

    $brief = route('playground.resource', [$organization, $resources['Project brief']]);
    $archive = route('playground.resource', [$organization, $resources['Restricted archive']]);

    $this->actingAs($viewer, 'web')->get(route('playground.organization', $organization))
        ->assertOk()->assertSee('Viewer dashboard')->assertSeeInOrder(['Project brief', 'Read allowed', 'Write denied'])
        ->assertSeeInOrder(['Restricted archive', 'Read denied', 'Write denied'])
        ->assertSee($brief)->assertDontSee($archive);

    $this->get($brief)->assertOk()->assertSee('Read only')->assertSee('Resource ID')
        ->assertSee('Write denied')->assertDontSee('Manage policies')->assertDontSee('Evaluate access');
    $this->get($archive)->assertOk()->assertSee('Read denied')->assertDontSee('Resource ID');
});

test('an owner can grant and revoke member write access without granting it to viewers', function () {
    $this->artisan('db:seed')
        ->expectsQuestion('Choose a shared local demo password (12–72 bytes)', 'synthetic-demo-password')
        ->assertSuccessful();

    $owner = User::query()->where('email', 'owner@policy-lab.test')->sole();
    $member = User::query()->where('email', 'member@policy-lab.test')->sole();
    $viewer = User::query()->where('email', 'viewer@policy-lab.test')->sole();
    $organization = $owner->organizations()->sole();
    $context = app(OrganizationContext::class);
    $resource = $context->run($organization->id, fn (): Resource => $organization->resources()->where('name', 'Project brief')->sole());
    $dashboard = route('playground.resource', [$organization, $resource]);
    $editor = route('playground.policies.index', [$organization, $resource]);
    $store = route('playground.policies.store', [$organization, $resource]);
    $grant = ['action' => 'write', 'role' => 'member', 'effect' => 'allow', 'idempotency_key' => (string) Str::uuid()];

    $this->actingAs($member, 'web')->get($dashboard)->assertOk()
        ->assertSee('Read allowed')->assertSee('Write denied')->assertDontSee('Manage policies');
    $this->get($editor)->assertForbidden();
    $this->post($store, $grant)->assertForbidden();

    $this->actingAsVerified($owner)->get($dashboard)->assertSee('Manage policies');
    $this->get($editor)->assertOk()->assertSee('Add a policy');
    $this->post($store, $grant)->assertRedirect($editor)->assertStatus(303);
    $this->post($store, $grant)->assertRedirect($editor)->assertStatus(303);
    $this->assertDatabaseCount('audit_logs', 1);
    $this->assertDatabaseCount('idempotency_keys', 1);

    $this->actingAs($member, 'web')->get($dashboard)->assertOk()->assertSee('Write allowed');
    $this->actingAs($viewer, 'web')->get($dashboard)->assertOk()->assertSee('Read allowed')->assertSee('Write denied');

    $policy = $context->run($organization->id, fn () => $resource->policies()->where('action', 'write')->sole());
    $this->actingAsVerified($owner)->put(route('playground.policies.update', [$organization, $resource, $policy]), [
        ...$grant,
        'effect' => 'deny',
        'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect($editor);
    $this->actingAs($member, 'web')->get($dashboard)->assertSee('Write denied');

    $delete = route('playground.policies.destroy', [$organization, $resource, $policy]);
    $key = ['idempotency_key' => (string) Str::uuid()];
    $this->actingAsVerified($owner)->delete($delete, $key)->assertRedirect($editor);
    $this->delete($delete, $key)->assertRedirect($editor);
    $this->assertDatabaseMissing('policies', ['id' => $policy->id]);
    $this->assertDatabaseCount('audit_logs', 3);
});

test('the demo seeder exits cleanly without creating accounts when the password is blank', function (?string $password) {
    $this->artisan('db:seed')
        ->expectsQuestion('Choose a shared local demo password (12–72 bytes)', $password)
        ->expectsOutputToContain('No password was entered.')
        ->assertFailed();

    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('organizations', 0);
})->with([[null], ['']]);

test('an existing demo email stops the seeder before the password prompt', function () {
    $existing = User::factory()->create(['email' => 'owner@policy-lab.test']);

    $this->artisan('db:seed')
        ->expectsOutputToContain('A demo email already exists.')
        ->doesntExpectOutputToContain('Shared demo password:')
        ->assertFailed();

    $this->assertDatabaseCount('users', 1);
    $this->assertDatabaseCount('organizations', 0);
    expect($existing->fresh()->password)->toBe($existing->password);
});

test('the demo seeder provisions all organization roles with a password chosen at the prompt', function () {
    $password = 'synthetic-<info>-password';
    $this->artisan('db:seed')
        ->expectsQuestion('Choose a shared local demo password (12–72 bytes)', $password)
        ->expectsOutput('owner@policy-lab.test')
        ->expectsOutput('admin@policy-lab.test')
        ->expectsOutput('member@policy-lab.test')
        ->expectsOutput('auditor@policy-lab.test')
        ->expectsOutput('viewer@policy-lab.test')
        ->expectsOutput('Shared demo password: '.$password)
        ->assertSuccessful();

    $organization = Organization::query()->sole();
    app(OrganizationContext::class)->run($organization->id, function () use ($password): void {
        $memberships = Membership::query()->with('user')->get();
        expect($memberships->map(fn (Membership $membership): string => $membership->role->value)->sort()->values()->all())
            ->toBe(['auditor', 'member', 'org_admin', 'org_owner', 'viewer']);
        expect($memberships->every(fn (Membership $membership): bool => Hash::check($password, $membership->user->password)))->toBeTrue();
    });
});

test('the homepage introduces the playground', function () {
    $this->withoutVite()->get('/')->assertOk()
        ->assertSee('Policy Lab')
        ->assertSee(route('playground.index'));
});

beforeEach(function () {
    $this->withoutVite();
});

test('the playground uses browser sign-in and sign-out', function () {
    $user = User::factory()->create();
    $this->get(route('playground.index'))->assertRedirect(route('login'));
    $this->get(route('login'))->assertOk()->assertSee('Sign in');
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'incorrect'])
        ->assertSessionHasErrors('email');
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('playground.index'));
    $this->assertAuthenticatedAs($user, 'web');
    $this->post(route('logout'))->assertRedirect(route('login'));
    $this->assertGuest('web');
});

test('members can evaluate their own access with the demo policies', function () {
    $user = User::factory()->create();
    $context = app(OrganizationContext::class);
    ResourceSeeder::seedFor($user, $context);
    $organization = $user->organizations()->sole();
    $foreign = Organization::factory()->create(['name' => 'Other organization']);
    $foreignResource = $context->run($foreign->id, fn (): Resource => Resource::factory()->for($foreign)->create());
    $resources = $context->run($organization->id, fn () => $organization->resources()->get()->keyBy('name'));

    $this->actingAsVerified($user)->get(route('playground.index'))
        ->assertOk()->assertSee('Playground demo')->assertDontSee('Other organization');
    $this->get(route('playground.organization', $organization))->assertOk()->assertSee('Project brief');
    $this->get(route('playground.resource', [$organization, $resources['Project brief']]))->assertOk();
    $this->post(route('playground.evaluate', [$organization, $resources['Project brief']]), ['action' => 'read'])
        ->assertOk()->assertSee('Allowed');
    $this->post(route('playground.evaluate', [$organization, $resources['Restricted archive']]), ['action' => 'read'])
        ->assertOk()->assertSee('Denied');
    $this->post(route('playground.evaluate', [$organization, $resources['Project brief']]), ['action' => 'invalid !'])
        ->assertSessionHasErrors('action');
    $this->get(route('playground.organization', $foreign))->assertNotFound();
    $this->get(route('playground.resource', [$organization, $foreignResource]))->assertNotFound();
});
