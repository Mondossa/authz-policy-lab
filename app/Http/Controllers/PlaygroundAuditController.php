<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\AuditTrail;
use App\Actions\IdempotentMutation;
use App\Http\Requests\PlaygroundMutationRequest;
use App\Models\AuditExport;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Policy;
use App\Models\Resource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class PlaygroundAuditController extends Controller
{
    public function index(Organization $organization): View
    {
        Gate::authorize('exportAudit', $organization);

        $events = AuditLog::query()
            ->whereIn('action', [
                'playground.policies.restore',
                'policies.store', 'policies.update', 'policies.destroy',
                'playground.policies.store', 'playground.policies.update', 'playground.policies.destroy',
            ])
            ->orderByDesc('sequence')
            ->paginate(15, pageName: 'history')
            ->withQueryString();

        $legacyPolicyIds = $events->getCollection()->whereNull('policy_change')->pluck('subject_id');
        $currentPolicies = Policy::query()->whereKey($legacyPolicyIds->all())->get()->keyBy('id');
        $resourceIds = $events->getCollection()->pluck('policy_change.resource_id')
            ->merge($currentPolicies->pluck('resource_id'))->filter()->unique();
        $resourceNames = Resource::query()->whereKey($resourceIds->all())->pluck('name', 'id');

        return view('playground-audit', [
            'organization' => $organization,
            'events' => $events,
            'currentPolicies' => $currentPolicies,
            'resourceNames' => $resourceNames,
            'exports' => AuditExport::query()->orderByDesc('id')->paginate(10, pageName: 'exports')->withQueryString(),
        ]);
    }

    public function store(
        PlaygroundMutationRequest $request,
        Organization $organization,
        IdempotentMutation $mutations,
        AuditTrail $audit,
    ): RedirectResponse {
        $mutations->handle(
            $organization,
            $request->user(),
            $request->ability(),
            'playground.'.$request->operation(),
            $request->idempotencyKey(),
            $request->payloadFingerprint([]),
            static function () use ($audit, $organization): array {
                $export = $audit->requestExport($organization->getKey());

                return ['status' => 204, 'body' => null, 'subject_id' => $export->getKey()];
            },
        );

        return to_route('playground.audit.index', $organization, 303)->with('audit-status', 'Audit export queued.');
    }
}
