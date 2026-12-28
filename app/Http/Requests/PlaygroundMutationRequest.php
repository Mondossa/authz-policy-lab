<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\OrganizationRole;
use Illuminate\Validation\Rule;

class PlaygroundMutationRequest extends CatalogMutationRequest
{
    public function ability(): string
    {
        if (str_starts_with($this->operation(), 'roles.')) {
            return 'manageMemberships';
        }
        if (str_starts_with($this->operation(), 'reviews.') || str_starts_with($this->operation(), 'duties.')) {
            return 'reviewAccess';
        }
        if (str_starts_with($this->operation(), 'access.')) {
            return $this->operation() === 'access.store' ? 'requestAccess' : 'reviewAccess';
        }

        if ($this->operation() === 'policies.restore') {
            return 'restorePolicy';
        }

        return str_starts_with($this->operation(), 'memberships.')
            ? 'manageMemberships'
            : parent::ability();
    }

    public function operation(): string
    {
        return str($this->route()->getName())->after('playground.')->toString();
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->request->all();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $operation = $this->operation();
        $rules = match (str_starts_with($operation, 'roles.') ? 'teams.'.substr($operation, 6) : $operation) {
            'teams.store' => ['name' => ['required', 'string', 'max:100']],
            'teams.join' => ['membership_id' => ['required', 'integer', 'min:1']],
            'teams.grant' => ['resource_id' => ['required', 'integer', 'min:1'], 'action' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9._:-]*\z/']],
            'teams.destroy','teams.leave','teams.revoke' => ['confirm_remove' => ['accepted']],
            'duties.preview','duties.store' => [
                'resource_id' => ['required', 'integer', 'min:1'],
                'first_action' => ['required', 'string', 'max:100', 'different:second_action', 'regex:/\A[a-z][a-z0-9._:-]*\z/'],
                'second_action' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9._:-]*\z/'],
                'reason' => ['required', 'string', 'max:500'],
                'preview' => ['nullable', 'string', 'size:64', Rule::requiredIf($this->operation() === 'duties.store')],
            ],
            'duties.destroy' => ['confirm_remove' => ['accepted']],
            'reviews.store' => ['name' => ['required', 'string', 'max:120'], 'due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today']],
            'reviews.decide' => [
                'decision' => ['required', Rule::in(['retain', 'flag', 'revoke', 'superseded'])],
                'justification' => ['required', 'string', 'max:1000'],
                'preview' => ['required_if:decision,revoke', 'nullable', 'string', 'size:64'],
            ],
            'access.store' => [
                'action' => ['required', 'string', Rule::in(['read', 'write'])],
                'hours' => ['required', 'integer', 'between:1,168'],
                'justification' => ['required', 'string', 'max:1000'],
            ],
            'access.approve', 'access.reject' => ['review_note' => ['nullable', 'string', 'max:1000']],
            'policies.restore' => ['expected_version' => ['required', 'integer', 'min:1']],
            'memberships.revokeInvitation' => [],
            'memberships.invite', 'memberships.store' => [
                'email' => ['required', 'string', 'email', 'max:255'],
                'role' => ['required', Rule::enum(OrganizationRole::class)],
            ],
            'memberships.update' => ['role' => ['required', Rule::enum(OrganizationRole::class)]],
            'memberships.destroy' => ['confirm_revoke' => ['accepted']],
            'resources.destroy' => ['confirm_delete' => ['accepted']],
            default => parent::rules(),
        };

        if ($this->operation() === 'duties.preview') {
            return $rules;
        }

        return $rules + ['idempotency_key' => ['required', 'uuid']];
    }

    protected function getRedirectUrl(): string
    {
        if (str_starts_with($this->operation(), 'duties.')) {
            return route('playground.duties.index', $this->route('organization'));
        }

        return parent::getRedirectUrl();
    }

    public function idempotencyKey(): string
    {
        return $this->validated('idempotency_key');
    }

    /** @param list<?string> $target */
    public function payloadFingerprint(array $target): string
    {
        $fields = $this->safe()->except('idempotency_key');
        ksort($fields);

        return hash('sha256', json_encode([$target, $fields], JSON_THROW_ON_ERROR));
    }
}
