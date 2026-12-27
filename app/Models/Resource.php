<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\ResourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;

#[Fillable(['name'])]
class Resource extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<ResourceFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return HasMany<Policy, $this> */
    public function policies(): HasMany
    {
        return $this->hasMany(Policy::class);
    }

    /** @return HasMany<PolicyVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(PolicyVersion::class);
    }

    public function resolveRouteBindingQuery(mixed $query, mixed $value, mixed $field = null): Builder|Relation
    {
        if (($field === null || $field === $this->getKeyName())
            && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
        ) {
            return $query->whereRaw('1 = 0');
        }

        return parent::resolveRouteBindingQuery($query, $value, $field);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['owner_id' => 'integer'];
    }
}
