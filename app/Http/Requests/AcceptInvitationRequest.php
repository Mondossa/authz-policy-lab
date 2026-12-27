<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class AcceptInvitationRequest extends FormRequest
{
    /** @return array<string,string> */
    public function messages(): array
    {
        return ['password.regex' => 'Use at most 72 bytes for your password and avoid null characters.'];
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $rules = ['idempotency_key' => ['required', 'uuid'], 'name' => ['sometimes', 'required', 'string', 'max:255']];
        if (! $this->user('web')) {
            $rules['name'] = ['required', 'string', 'max:255'];
            $rules['password'] = ['required', 'string', 'confirmed', Password::min(12), 'regex:/\\A[^\\x00]{1,72}\\z/'];
        }

        return $rules;
    }
}
