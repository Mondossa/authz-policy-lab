<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(getenv('AUTHZ_POSTGRES_TEST') === '1' ? DatabaseTransactions::class : RefreshDatabase::class);

beforeEach(function (): void {
    $this->organization = Organization::factory()->create();
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->member = User::factory()->create();
    $this->viewer = User::factory()->create();
    $this->context = app(OrganizationContext::class);
    $this->resource = $this->context->run($this->organization->id, function (): Resource {
        foreach ([
            [$this->owner, OrganizationRole::OrgOwner],
            [$this->member, OrganizationRole::Member],
            [$this->viewer, OrganizationRole::Viewer],
        ] as [$user, $role]) {
            Membership::factory()->for($this->organization)->for($user)->create(['role' => $role]);
        }

        return Resource::factory()->for($this->organization)->create();
    });
    $this->applicationClient = ApplicationClient::factory()->for($this->organization)->create();
    $this->applicationToken = $this->applicationClient->createToken('integration', [ApplicationClient::AUTHORIZE_ABILITY])->plainTextToken;
    $this->address = [$this->organization, $this->resource];
    $this->authorizeUrl = route('api.v1.organizations.resources.authorize', $this->address, absolute: false);
});

test('a relying backend enforces the live member grant and still rejects a viewer write', function (): void {
    $documents = Storage::fake('local');
    $document = 'consumer-document.txt';
    $documents->put($document, 'Original content');
    // The backend gets this identity from its authenticated session and owns the document it updates.
    $writeAs = function (User $signedInUser, string $replacement) use ($documents, $document): int {
        Auth::forgetGuards();
        $decision = $this->postJson($this->authorizeUrl, [
            'subject_id' => $signedInUser->id,
            'action' => 'write',
        ], ['Authorization' => 'Bearer '.$this->applicationToken])->assertOk();

        if ($decision->json('data.allowed') !== true) {
            return 403;
        }

        $documents->put($document, $replacement);

        return 204;
    };

    expect($writeAs($this->member, 'Too early'))->toBe(403)
        ->and($documents->get($document))->toBe('Original content');

    Auth::forgetGuards();
    $this->postJson(route('api.v1.organizations.policies.store', $this->address, absolute: false), [
        'action' => 'write',
        'role' => 'member',
        'effect' => 'allow',
    ], [
        'Authorization' => 'Bearer '.$this->owner->createToken('owner')->plainTextToken,
        'Idempotency-Key' => (string) Str::uuid(),
    ])->assertCreated();
    $this->assertDatabaseHas('audit_logs', ['organization_id' => $this->organization->id, 'action' => 'policies.store']);

    expect($writeAs($this->member, 'Member update'))->toBe(204)
        ->and($writeAs($this->viewer, 'Viewer update'))->toBe(403)
        ->and($documents->get($document))->toBe('Member update');

    $this->context->run($this->organization->id, fn () => Membership::query()->whereBelongsTo($this->member)->delete());

    expect($writeAs($this->member, 'Former member update'))->toBe(403)
        ->and($documents->get($document))->toBe('Member update');
    $this->assertDatabaseCount('audit_logs', 1);
    $this->assertDatabaseCount('idempotency_keys', 1);
});

test('application credentials cannot cross tenants or use the human API', function (): void {
    $this->context->run($this->organization->id, fn (): Policy => Policy::factory()
        ->for($this->organization)->for($this->resource)->create(['action' => 'write', 'role' => OrganizationRole::Member]));
    $foreign = Organization::factory()->create();
    $foreignSubject = User::factory()->create();
    $foreignResource = $this->context->run($foreign->id, function () use ($foreign, $foreignSubject): Resource {
        Membership::factory()->for($foreign)->for($foreignSubject)->create(['role' => OrganizationRole::Member]);

        return Resource::factory()->for($foreign)->create();
    });
    $headers = ['Authorization' => 'Bearer '.$this->applicationToken];
    $payload = ['action' => 'write', 'subject_id' => $foreignSubject->id];
    $routeName = 'api.v1.organizations.resources.authorize';

    $this->postJson(route($routeName, [$foreign, $foreignResource], absolute: false), $payload, $headers)->assertNotFound();
    $this->postJson(route($routeName, [$this->organization, $foreignResource], absolute: false), $payload, $headers)->assertNotFound();
    $this->postJson($this->authorizeUrl, $payload, $headers)->assertOk()->assertExactJson(['data' => ['allowed' => false]]);
    $this->postJson($this->authorizeUrl, ['subject_id' => User::query()->max('id') + 1] + $payload, $headers)
        ->assertOk()->assertExactJson(['data' => ['allowed' => false]]);
    $this->putJson(route('api.v1.organizations.resources.update', $this->address, absolute: false), [
        'name' => 'Unauthorized resource name',
    ], $headers + ['Idempotency-Key' => (string) Str::uuid()])->assertUnauthorized();
    $this->assertDatabaseCount('audit_logs', 0);
});

test('only an active application bearer token with the authorization ability can check access', function (): void {
    $payload = ['action' => 'write', 'subject_id' => $this->member->id];
    $this->postJson($this->authorizeUrl, $payload)->assertUnauthorized();

    $ownerToken = $this->owner->createToken('owner')->plainTextToken;
    $limited = $this->applicationClient->createToken('limited', ['unrelated'])->plainTextToken;
    $expired = $this->applicationClient->createToken('expired', [ApplicationClient::AUTHORIZE_ABILITY], now()->subMinute())->plainTextToken;
    foreach ([[$ownerToken, 403], [$limited, 403], [$expired, 401]] as [$token, $status]) {
        Auth::forgetGuards();
        $this->postJson($this->authorizeUrl, $payload, ['Authorization' => 'Bearer '.$token])->assertStatus($status);
    }

    Auth::forgetGuards();
    $this->postJson($this->authorizeUrl, ['subject_id' => 0, 'action' => 'Invalid'], [
        'Authorization' => 'Bearer '.$this->applicationToken,
    ])->assertUnprocessable()->assertJsonValidationErrors(['subject_id', 'action']);
});

test('an operator issues an expiring token and can revoke it only for its organization and client', function (): void {
    $this->artisan('authz:application-token', ['organization' => $this->organization->id, 'client' => 'Document backend'])
        ->assertSuccessful();
    $client = $this->organization->applicationClients()->where('name', 'Document backend')->sole();
    $token = $client->tokens()->sole();
    expect($token->abilities)->toBe([ApplicationClient::AUTHORIZE_ABILITY])
        ->and($token->expires_at->isFuture())->toBeTrue();

    $foreign = Organization::factory()->create();
    $args = ['client' => $client->name, '--revoke' => $token->id];
    $this->artisan('authz:application-token', ['organization' => $foreign->id] + $args)->assertFailed();
    $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->id]);
    $this->artisan('authz:application-token', ['organization' => $this->organization->id] + $args)->assertSuccessful();
    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);
});
