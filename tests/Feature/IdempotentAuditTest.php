<?php

declare(strict_types=1);

use App\Actions\AuditTrail;
use App\Enums\OrganizationRole;
use App\Jobs\GenerateAuditExport;
use App\Jobs\VerifyAuditEvent;
use App\Models\AuditLog;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(getenv('AUTHZ_POSTGRES_TEST') === '1' ? DatabaseTransactions::class : RefreshDatabase::class);

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->actor = User::factory()->withTwoFactor()->create();
    $this->context = app(OrganizationContext::class);
    $this->membership = $this->context->run($this->organization->id, fn (): Membership => Membership::factory()
        ->for($this->organization)->for($this->actor)->create(['role' => OrganizationRole::OrgOwner]));
    $this->headers = ['Authorization' => 'Bearer '.$this->actor->createToken('stage-five')->plainTextToken];
    $this->storeUrl = route('api.v1.organizations.resources.store', $this->organization);
});

test('an idempotency key is required and canonical replay has one write and one queued audit event', function () {
    $data = ['name' => 'Contract', 'owner_id' => $this->actor->id];
    $this->postJson($this->storeUrl, $data, $this->headers)
        ->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');

    $headers = $this->headers + ['Idempotency-Key' => 'create-contract'];
    $created = $this->postJson($this->storeUrl, $data, $headers)->assertCreated();
    $replayed = $this->postJson($this->storeUrl, array_reverse($data, true), $headers)->assertCreated();
    expect($replayed->getContent())->toBe($created->getContent());

    $this->postJson($this->storeUrl, ['name' => 'Changed'] + $data, $headers)->assertUnprocessable();
    $this->assertDatabaseCount('resources', 1);
    $this->assertDatabaseCount('audit_logs', 1);
    $this->assertDatabaseCount('idempotency_keys', 1);
    $this->assertDatabaseCount('jobs', 1);
    $this->assertDatabaseHas('idempotency_keys', ['key_hash' => hash('sha256', 'create-contract')]);
});

test('target identity participates in replay and deletes can be replayed after the target is gone', function () {
    [$first, $second] = $this->context->run($this->organization->id, fn (): array => Resource::factory()
        ->count(2)->for($this->organization)->create()->all());

    $headers = $this->headers + ['Idempotency-Key' => 'same-target'];
    $updateUrl = route('api.v1.organizations.resources.update', [$this->organization, $first]);
    $this->putJson($updateUrl, ['name' => 'Updated'], $headers)->assertOk()->assertJsonPath('data.id', $first->id);
    $this->putJson(route('api.v1.organizations.resources.update', [$this->organization, $second]), ['name' => 'Updated'], $headers)
        ->assertUnprocessable();

    $deleteUrl = route('api.v1.organizations.resources.destroy', [$this->organization, $first]);
    $this->deleteJson($deleteUrl, [], $headers)->assertNoContent();
    $this->deleteJson($deleteUrl, [], $headers)->assertNoContent();

    $this->assertDatabaseCount('audit_logs', 2);
    $this->assertDatabaseCount('resources', 1);
});

test('policy writes go through the evaluator catalog and can be replayed', function () {
    $resource = $this->context->run($this->organization->id, fn (): Resource => Resource::factory()
        ->for($this->organization)->for($this->actor, 'owner')->create());
    $address = [$this->organization, $resource];
    $store = route('api.v1.organizations.policies.store', $address);
    $headers = $this->headers + ['Idempotency-Key' => 'policy-catalog'];
    $data = ['action' => 'read', 'role' => 'org_owner', 'effect' => 'allow', 'owner_only' => true];
    $id = $this->postJson($store, $data, $headers)->assertCreated()->json('data.id');

    $evaluate = route('api.v1.organizations.resources.evaluate', $address);
    $this->postJson($evaluate, ['action' => 'read'], $this->headers)->assertOk()->assertJsonPath('data.allowed', true);

    $update = route('api.v1.organizations.policies.update', [...$address, $id]);
    $changed = ['effect' => 'deny'] + $data;
    $this->putJson($update, $changed, $headers)->assertOk()->assertJsonPath('data.effect', 'deny');
    $this->putJson($update, $changed, $headers)->assertOk()->assertJsonPath('data.effect', 'deny');
    $this->postJson($evaluate, ['action' => 'read'], $this->headers)->assertOk()->assertJsonPath('data.allowed', false);

    $delete = route('api.v1.organizations.policies.destroy', [...$address, $id]);
    $this->deleteJson($delete, [], $headers)->assertNoContent();
    $this->deleteJson($delete, [], $headers)->assertNoContent();

    $this->assertDatabaseCount('policies', 0);
    $this->assertDatabaseCount('audit_logs', 3);
});

test('authorization is checked again before replay', function () {
    $headers = $this->headers + ['Idempotency-Key' => 'role-check'];
    $this->postJson($this->storeUrl, ['name' => 'Scoped contract'], $headers)->assertCreated();
    $this->context->run($this->organization->id, fn () => $this->membership->update(['role' => OrganizationRole::Viewer]));

    $this->postJson($this->storeUrl, ['name' => 'Scoped contract'], $headers)->assertForbidden();
    $this->assertDatabaseCount('audit_logs', 1);
});

test('removing membership hides the organization before a stored response can be replayed', function () {
    $headers = $this->headers + ['Idempotency-Key' => 'revoked-membership'];
    $this->postJson($this->storeUrl, ['name' => 'Contract'], $headers)->assertCreated();
    $this->context->run($this->organization->id, fn () => $this->membership->delete());

    $this->postJson($this->storeUrl, ['name' => 'Contract'], $headers)->assertNotFound();
    $this->assertDatabaseCount('resources', 1);
    $this->assertDatabaseCount('audit_logs', 1);
    $this->assertDatabaseCount('jobs', 1);
});

test('tenant scope isolates replay and prevents catalog writes through a foreign organization', function () {
    $otherOrganization = Organization::factory()->create();
    $this->context->run($otherOrganization->id, fn (): Membership => Membership::factory()
        ->for($otherOrganization)->for($this->actor)->create(['role' => OrganizationRole::OrgAdmin]));

    $headers = $this->headers + ['Idempotency-Key' => 'same-client-key'];
    $first = $this->postJson($this->storeUrl, ['name' => 'Contract'], $headers)->assertCreated()->json('data.id');
    $otherStore = route('api.v1.organizations.resources.store', $otherOrganization);
    $second = $this->postJson($otherStore, ['name' => 'Contract'], $headers)->assertCreated()->json('data.id');
    expect($second)->not->toBe($first);

    $foreign = route('api.v1.organizations.resources.update', [$otherOrganization, $first]);
    $this->putJson($foreign, ['name' => 'Incorrect tenant'], $headers)->assertNotFound();

    $this->assertDatabaseCount('audit_logs', 2);
    $this->assertDatabaseCount('idempotency_keys', 2);
});

test('expired keys are reusable only after pruning', function () {
    $headers = $this->headers + ['Idempotency-Key' => 'expires'];
    $original = $this->postJson($this->storeUrl, ['name' => 'Contract'], $headers)->assertCreated()->json('data.id');
    $this->travel(24)->hours();
    $this->postJson($this->storeUrl, ['name' => 'Contract'], $headers)->assertConflict();
    $this->artisan('idempotency:prune')->assertSuccessful();

    $new = $this->postJson($this->storeUrl, ['name' => 'Contract'], $headers)->assertCreated()->json('data.id');
    expect($new)->not->toBe($original);
    $this->assertDatabaseCount('audit_logs', 2);
});

test('a rollback removes the mutation, replay record, audit entry and database queue job', function () {
    expect(function (): void {
        DB::transaction(function (): void {
            $this->postJson($this->storeUrl, ['name' => 'Rolled back'], $this->headers + ['Idempotency-Key' => 'rollback'])
                ->assertCreated();
            $this->assertDatabaseCount('jobs', 1);
            throw new RuntimeException('Rollback requested.');
        });
    })->toThrow(RuntimeException::class, 'Rollback requested.');

    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('audit_logs', 0);
    $this->assertDatabaseCount('idempotency_keys', 0);
    $this->assertDatabaseCount('resources', 0);
});

test('database triggers protect audit history and verification detects altered content', function () {
    $this->postJson($this->storeUrl, ['name' => 'Contract'], $this->headers + ['Idempotency-Key' => 'immutable'])->assertCreated();
    $event = $this->context->run($this->organization->id, fn (): AuditLog => AuditLog::query()->firstOrFail());

    expect(fn () => DB::transaction(fn () => DB::table('audit_logs')->where('id', $event->id)->update(['action' => 'changed'])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('audit_logs')->where('id', $event->id)->delete()))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('audit_logs')->upsert([$event->getAttributes()], ['id'], ['action'])))
        ->toThrow(QueryException::class);

    $audit = app(AuditTrail::class);
    $audit->verify($event, 1, null);
    expect(fn () => $audit->verify($event, 1, str_repeat('0', 64)))->toThrow(RuntimeException::class);
    $event->action = 'changed';
    expect(fn () => $audit->verify($event, 1, null))->toThrow(RuntimeException::class);
});

test('the database queue exports a verified snapshot and duplicate delivery leaves the artifact unchanged', function () {
    Storage::fake('audit');
    $this->postJson($this->storeUrl, ['name' => 'Excluded from audit'], $this->headers + ['Idempotency-Key' => 'first'])
        ->assertCreated();
    $this->postJson($this->storeUrl, ['name' => 'Also excluded'], $this->headers + ['Idempotency-Key' => 'second'])
        ->assertCreated();

    $url = route('api.v1.organizations.audit-exports.store', $this->organization);
    $exportHeaders = $this->headers + ['Idempotency-Key' => 'export'];
    $exportId = $this->postJson($url, [], $exportHeaders)->assertAccepted()->json('data.id');
    $this->postJson($url, [], $exportHeaders)->assertAccepted()->assertJsonPath('data.id', $exportId);
    $download = route('api.v1.organizations.audit-exports.show', [$this->organization, $exportId]);
    $this->getJson($download, $this->headers)->assertAccepted();

    $queue = Queue::connection('audit');
    for ($jobNumber = 0; $jobNumber < 4; $jobNumber++) {
        $job = $queue->pop('audit');
        expect($job)->not->toBeNull();
        $job->fire();
    }
    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('audit_logs', 3);

    $response = $this->get($download, $this->headers)->assertOk()->assertHeader('Content-Type', 'application/x-ndjson');
    $contents = $response->streamedContent();
    $events = array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim($contents)));
    expect($events)->toHaveCount(2)
        ->and($events[0]['previous_hash'])->toBeNull()
        ->and($events[1]['previous_hash'])->toBe($events[0]['hash'])
        ->and($contents)->not->toContain('Excluded from audit');

    app()->call([(new GenerateAuditExport($this->organization->id, $exportId)), 'handle']);
    app()->call([(new VerifyAuditEvent($this->organization->id, 1)), 'handle']);
    expect(Storage::disk('audit')->get($this->organization->id.'/'.$exportId.'.ndjson'))->toBe($contents);

    $this->context->run($this->organization->id, fn () => $this->membership->update(['role' => OrganizationRole::Viewer]));
    $this->getJson($download, $this->headers)->assertForbidden();
    $this->postJson($url, [], $exportHeaders)->assertForbidden();
});

test('a worker retries an export after a transient storage failure', function () {
    Exceptions::fake();
    $storage = Mockery::mock(FilesystemAdapter::class);
    $storage->shouldReceive('put')->once()->andThrow(new RuntimeException('Simulated storage interruption.'));
    Storage::set('audit', $storage);

    $url = route('api.v1.organizations.audit-exports.store', $this->organization);
    $exportId = $this->postJson($url, [], $this->headers + ['Idempotency-Key' => 'retry-export'])
        ->assertAccepted()->json('data.id');
    $download = route('api.v1.organizations.audit-exports.show', [$this->organization, $exportId]);
    /** @var Worker $worker */
    $worker = app('queue.worker');
    $options = new WorkerOptions(sleep: 0);
    $worker->runNextJob('audit', 'audit', $options);

    $this->getJson($download, $this->headers)->assertAccepted();
    $this->assertDatabaseHas('jobs', ['queue' => 'audit', 'attempts' => 1]);
    $this->assertDatabaseCount('failed_jobs', 0);
    expect($this->context->id())->toBeNull();

    $disk = Storage::fake('audit');
    $this->travel(16)->seconds();
    $worker->runNextJob('audit', 'audit', $options);
    $worker->runNextJob('audit', 'audit', $options);

    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('audit_logs', 1);
    expect($disk->get($this->organization->id.'/'.$exportId.'.ndjson'))->toBe('');
    $this->get($download, $this->headers)->assertOk();
});
