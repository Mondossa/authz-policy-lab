<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\ApplicationClient;
use App\Models\Resource;
use Illuminate\Foundation\Http\FormRequest;

class ApplicationAuthorizationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $client = $this->user();
        $resource = $this->route('resource');

        return $client instanceof ApplicationClient
            && $resource instanceof Resource
            && (int) $client->organization_id === (int) $resource->organization_id;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array{subject_id: list<string>, action: list<string>}
     */
    public function rules(): array
    {
        return [
            'subject_id' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9._:-]*\z/'],
        ];
    }
}
