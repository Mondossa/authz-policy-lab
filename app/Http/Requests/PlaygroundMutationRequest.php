<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\OrganizationRole;
use Illuminate\Validation\Rule;

class PlaygroundMutationRequest extends CatalogMutationRequest
{
    public function ability(): string
    {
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
        $rules = match ($this->operation()) {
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

        return $rules + ['idempotency_key' => ['required', 'uuid']];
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
