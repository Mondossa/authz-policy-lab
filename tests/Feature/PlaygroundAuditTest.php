<?php

declare(strict_types=1);

use App\Actions\AuditTrail;
use App\Enums\OrganizationRole;
use App\Models\AuditExport;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use App\Models\User;
use App\Tenancy\OrganizationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('auditors can see an owner grant and download their organization audit snapshot', function () {
    $this->withoutVite();
    Storage::fake('audit');
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $owner = User::factory()->create();
    $auditor = User::factory()->create();
    $member = User::factory()->create();
    $context = app(OrganizationContext::class);
    $resource = $context->run($organization->id, function () use ($organization, $owner, $auditor, $member): Resource {
        foreach ([[$owner, OrganizationRole::OrgOwner], [$auditor, OrganizationRole::Auditor], [$member, OrganizationRole::Member]] as [$user, $role]) {
            Membership::factory()->for($organization)->for($user)->create(['role' => $role]);
        }

        $resource = Resource::factory()->for($organization)->create(['name' => 'Project brief']);
        $legacyPolicy = Policy::factory()->for($organization)->for($resource)->create();
        app(AuditTrail::class)->append($organization->id, OrganizationRole::OrgAdmin, 'policies.store', $legacyPolicy->id);

        return $resource;
    });

    $this->actingAsVerified($owner)->post(route('playground.policies.store', [$organization, $resource]), [
        'action' => 'write',
        'role' => 'member',
        'effect' => 'allow',
        'idempotency_key' => (string) Str::uuid(),
    ])->assertRedirect();

    $dashboard = route('playground.audit.index', $organization);
    $requestExport = route('playground.audit-exports.store', $organization);
    $exportRequest = ['idempotency_key' => (string) Str::uuid()];
    $this->actingAs($member, 'web')->get($dashboard)->assertForbidden();
    $this->post($requestExport, $exportRequest)->assertForbidden();

    $this->actingAs($auditor, 'web')->get(route('playground.organization', $organization))
        ->assertOk()->assertSee('Audit dashboard');
    $this->get($dashboard)->assertOk()->assertSee('Policy added')->assertSee('Org Owner')
        ->assertSeeInOrder(['Allow', 'write', 'for Member', 'on Project brief'])
        ->assertSee('Current policy:');
    $this->get(route('playground.audit.index', $otherOrganization))->assertNotFound();
    $this->post($requestExport, $exportRequest)->assertRedirect($dashboard)->assertStatus(303);
    $this->post($requestExport, $exportRequest)->assertRedirect($dashboard);
    $this->assertDatabaseCount('audit_exports', 1);
    $this->get($dashboard)->assertOk()->assertSee('Pending');

    $queue = Queue::connection('audit');
    while ($job = $queue->pop('audit')) {
        $job->fire();
    }

    $export = $context->run($organization->id, fn (): AuditExport => AuditExport::query()->sole());
    $this->get($dashboard)->assertOk()->assertSee('Download NDJSON');
    $download = route('playground.audit-exports.show', [$organization, $export]);
    $response = $this->get($download)->assertOk()->assertDownload('organization-audit-'.$export->id.'.ndjson');
    $entries = array_map(
        static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        explode("\n", trim($response->streamedContent())),
    );

    expect($entries)->toHaveCount(2)
        ->and(array_key_exists('policy_change', $entries[0]))->toBeFalse()
        ->and($entries[1]['actor_role'])->toBe('org_owner')
        ->and($entries[1]['policy_change'])->toBe([
            'action' => 'write',
            'conditional' => false,
            'effect' => 'allow',
            'resource_id' => $resource->id,
            'role' => 'member',
        ]);

    $context->run($otherOrganization->id, fn (): Membership => Membership::factory()
        ->for($otherOrganization)->for($auditor)->create(['role' => OrganizationRole::Auditor]));
    $this->get(route('playground.audit.index', $otherOrganization))->assertOk()->assertDontSee('Project brief');
    $this->get(route('playground.audit-exports.show', [$otherOrganization, $export]))->assertNotFound();
    $this->actingAs($member, 'web')->get($download)->assertForbidden();
});
