<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\IdempotentMutation;
use App\Actions\ManageAccessRequest;
use App\Enums\OrganizationRole;
use App\Http\Requests\PlaygroundMutationRequest;
use App\Models\AccessRequest;
use App\Models\Membership;
use App\Models\Organization;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PlaygroundAccessRequestController extends Controller
{
    public function index(Request $request, Organization $organization): View
    {
        Gate::authorize('viewAccessRequests', $organization);
        $membership = Membership::query()->whereBelongsTo($request->user())->firstOrFail();
        $query = AccessRequest::query()->with(['requester:id,name', 'reviewer:id,name']);
        if ($membership->role === OrganizationRole::Member) {
            $query->where('membership_id', $membership->id);
        }

        $canReview = Gate::allows('reviewAccess', $organization);
        $pending = (clone $query)->whereNull('decision')->whereNull('cancelled_at')->count();
        $requests = $query->orderByRaw('case when decision is null and cancelled_at is null then 0 else 1 end')
            ->latest('id')->paginate(15);

        return view('playground-access-requests', compact('organization', 'requests', 'pending', 'canReview'));
    }

    public function mutate(PlaygroundMutationRequest $request, Organization $organization, IdempotentMutation $mutations, ManageAccessRequest $access): RedirectResponse
    {
        $operation = $request->operation();
        $target = $request->route('resourceId') ?? $request->route('requestId');
        $mutations->handle(
            $organization,
            $request->user(),
            $request->ability(),
            'playground.'.$operation,
            $request->idempotencyKey(),
            $request->payloadFingerprint([$target]),
            static function () use ($access, $request, $operation, $target): array {
                $record = $access->handle($request->user(), $operation, $target, $request->validated());

                return ['status' => 204, 'body' => null, 'subject_id' => $record->id];
            }
        );

        return to_route('playground.access.index', $organization, 303)->with('access-status', match ($operation) {
            'access.store' => 'Request submitted for owner review.',
            'access.approve' => 'Temporary access approved.',
            'access.reject' => 'Request rejected.',
        });
    }
}
