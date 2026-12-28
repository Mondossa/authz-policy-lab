<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\OrganizationRole;
use App\Models\Organization;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PermissionMatrixRequest extends FormRequest
{
    public function authorize(): Response
    {
        $organization = $this->route('organization');

        return $organization instanceof Organization
            ? Gate::inspect('manageCatalog', $organization)
            : Response::denyAsNotFound();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'custom_role' => ['nullable', 'integer', 'min:1'],
            'person' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(OrganizationRole::class)],
            'resource' => ['nullable', 'string', 'max:100'],
            'resource_id' => ['nullable', 'integer', 'min:1'],
            'action' => ['nullable', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9._:-]*\z/'],
            'people_page' => ['sometimes', 'integer', 'between:1,10000000'],
            'resources_page' => ['sometimes', 'integer', 'between:1,10000000'],
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('playground.permissions.index', $this->route('organization'));
    }
}
