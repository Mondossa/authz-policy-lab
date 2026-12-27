<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Actions\TwoFactorAuthentication;
use Illuminate\Foundation\Http\FormRequest;

class TwoFactorRequest extends FormRequest
{
    /** @return array<string,mixed> */
    public function rules(TwoFactorAuthentication $twoFactor): array
    {
        $code = ['required', 'string', 'max:64'];
        if ($this->routeIs('two-factor.verify', 'two-factor.confirm')) {
            return ['code' => $code];
        }

        $rules = ['current_password' => ['required', 'string', 'max:255', 'current_password:web']];
        if ($this->user('web')->twoFactorEnabled() && ! ($this->routeIs('two-factor.begin') && $twoFactor->recentlyRecovered())) {
            $rules['code'] = $code;
        }

        return $rules;
    }
}
