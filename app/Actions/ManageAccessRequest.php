<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganizationRole;
use App\Jobs\SendAccessRequestUpdate;
use App\Jobs\SendInvitation;
use App\Models\AccessRequest;
use App\Models\Membership;
use App\Models\Resource;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ManageAccessRequest
{
    public function __construct(private readonly EvaluatePolicyAction $evaluator) {}

    /** @param array<string,mixed> $fields */
    public function handle(User $actor, string $operation, string $target, array $fields): AccessRequest
    {
        $id = filter_var($target, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        $request = $operation === 'access.store'
            ? $this->submit($actor, Resource::query()->findOrFail($id), $fields)
            : $this->decide($actor, AccessRequest::query()->lockForUpdate()->findOrFail($id), $operation, $fields['review_note'] ?? null);

        if (SendInvitation::canDeliver()) {
            SendAccessRequestUpdate::dispatch($request->organization_id, $request->id, $operation === 'access.store')
                ->onConnection('audit')->beforeCommit();
        }

        return $request;
    }

    /** @param array<string,mixed> $fields */
    private function submit(User $actor, Resource $resource, array $fields): AccessRequest
    {
        $membership = Membership::query()->whereBelongsTo($actor)->firstOrFail();
        $action = $fields['action'];
        if (AccessRequest::outstanding()->where('membership_id', $membership->id)->where('resource_id', $resource->id)->where('action', $action)->exists()) {
            throw ValidationException::withMessages(['action' => 'You already have a pending request or an active grant for this action.']);
        }
        if ($this->evaluator->handle($actor, $resource, $action)) {
            throw ValidationException::withMessages(['action' => 'You already have this access.']);
        }

        $request = new AccessRequest;
        $request->forceFill([
            'organization_id' => $resource->organization_id,
            'membership_id' => $membership->id,
            'user_id' => $actor->id,
            'resource_id' => $resource->id,
            'resource_name' => $resource->name,
            'action' => $action,
            'hours' => $fields['hours'],
            'justification' => $fields['justification'],
        ])->save();

        return $request;
    }

    private function decide(User $actor, AccessRequest $request, string $operation, ?string $note): AccessRequest
    {
        abort_if($request->user_id === $actor->id, 403);
        abort_unless($request->status() === 'Pending', 409, 'This request has already been closed.');
        $approve = $operation === 'access.approve';
        if ($approve) {
            $member = Membership::query()->where('user_id', $request->user_id)->where('role', OrganizationRole::Member->value)->findOrFail($request->membership_id);
            $resource = Resource::query()->findOrFail($request->resource_id);
            if ($this->evaluator->explicitlyDenied($member, $resource, $request->action)) {
                throw ValidationException::withMessages(['decision' => 'An explicit deny policy blocks approval. Review the policy or reject this request.']);
            }
        }
        $time = now();
        $request->forceFill([
            'decision' => $approve ? 'approved' : 'rejected',
            'reviewer_id' => $actor->id,
            'review_note' => $note,
            'decided_at' => $time,
            'expires_at' => $approve ? $time->copy()->addHours($request->hours) : null,
        ])->save();

        return $request;
    }
}
