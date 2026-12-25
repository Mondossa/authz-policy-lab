<?php

declare(strict_types=1);

namespace App\Tenancy;

use Closure;
use LogicException;

final class OrganizationContext
{
    private ?int $organizationId = null;

    public function id(): ?int
    {
        return $this->organizationId;
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function run(int $organizationId, Closure $callback): mixed
    {
        if ($organizationId <= 0 || $this->organizationId !== null) {
            throw new LogicException('An organization context requires a valid ID and cannot be nested.');
        }

        $this->organizationId = $organizationId;

        try {
            return $callback();
        } finally {
            $this->organizationId = null;
        }
    }
}
