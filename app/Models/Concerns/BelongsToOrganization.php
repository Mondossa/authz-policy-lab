<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Organization;
use App\Tenancy\OrganizationContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToOrganization
{
    protected static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope('organization', static function (Builder $query): void {
            $organizationId = app(OrganizationContext::class)->id();

            if ($organizationId === null) {
                $query->whereRaw('1 = 0');

                return;
            }

            $query->where($query->qualifyColumn('organization_id'), $organizationId);
        });

        static::saving(static function (self $model): void {
            $model->ensureOrganizationForWrite();
        });

        static::deleting(static function (self $model): void {
            $model->ensureOrganizationForWrite();
        });
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    private function ensureOrganizationForWrite(): void
    {
        $organizationId = app(OrganizationContext::class)->id();

        if ($organizationId === null
            || (string) $this->getAttribute('organization_id') !== (string) $organizationId
            || ($this->exists && (string) $this->getRawOriginal('organization_id') !== (string) $organizationId)
        ) {
            throw new AuthorizationException('A tenant-owned record requires its organization context.');
        }
    }
}
