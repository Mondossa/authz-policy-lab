<?php

declare(strict_types=1);

namespace App\Http\Requests;

class PreviewPolicyRequest extends CatalogMutationRequest
{
    public function operation(): string
    {
        return 'policies.'.str($this->route()->getName())->afterLast('.');
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->request->all();
    }

    protected function getRedirectUrl(): string
    {
        return route('playground.policies.index', [$this->route('organization'), $this->route('resource')]);
    }
}
