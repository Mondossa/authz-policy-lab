<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\OrganizationRole;
use App\Enums\PolicyEffect;
use App\Models\Organization;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;
use stdClass;

class CatalogMutationRequest extends FormRequest
{
    public function authorize(): Response
    {
        $organization = $this->route('organization');

        return $organization instanceof Organization
            ? Gate::inspect($this->ability(), $organization)
            : Response::denyAsNotFound();
    }

    public function ability(): string
    {
        return $this->operation() === 'audit-exports.store' ? 'exportAudit' : 'manageCatalog';
    }

    public function operation(): string
    {
        return str($this->route()->getName())->after('api.v1.organizations.')->toString();
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->json()->all();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->operation()) {
            'resources.store', 'resources.update' => [
                'name' => ['required', 'string', 'max:255'],
                'owner_id' => ['nullable', 'integer', 'min:1'],
            ],
            'policies.store', 'policies.update' => [
                'action' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9._:-]*\z/'],
                'role' => ['required', Rule::enum(OrganizationRole::class)],
                'effect' => ['required', Rule::enum(PolicyEffect::class)],
                'environment' => ['nullable', 'string', 'max:255'],
                'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i:s\Z'],
                'ends_at' => [
                    'nullable',
                    'date_format:Y-m-d\TH:i:s\Z',
                    Rule::when(($this->validationData()['starts_at'] ?? null) !== null, ['after:starts_at']),
                ],
                'owner_only' => ['sometimes', 'boolean'],
            ],
            default => [],
        };
    }

    public function idempotencyKey(): string
    {
        $keys = $this->headers->all('Idempotency-Key');

        if (count($keys) !== 1 || preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $keys[0]) !== 1) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'Supply one valid Idempotency-Key header.']);
        }

        return $keys[0];
    }

    /** @param list<?string> $target */
    public function payloadFingerprint(array $target): string
    {
        $content = $this->getContent();

        try {
            $payload = $content === '' ? new stdClass : json_decode($content, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['payload' => 'Send a valid JSON object.']);
        }

        if ($payload === [] && $this->rules() === []) {
            $payload = new stdClass;
        }

        if (! $payload instanceof stdClass || ($content !== '' && ! $this->isJson())) {
            throw ValidationException::withMessages(['payload' => 'Send a valid JSON object.']);
        }

        return hash('sha256', json_encode([$target, $this->canonicalize($payload)], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function canonicalize(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);

            return (object) array_map($this->canonicalize(...), $properties);
        }

        return is_array($value) ? array_map($this->canonicalize(...), $value) : $value;
    }
}
