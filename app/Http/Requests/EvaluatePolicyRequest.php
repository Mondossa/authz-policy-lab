<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class EvaluatePolicyRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): Response
    {
        $resource = $this->route('resource');

        return $resource instanceof Resource
            ? Gate::inspect('view', $resource)
            : Response::denyAsNotFound();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array{action: list<string>}
     */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9._:-]*\z/'],
        ];
    }
}
