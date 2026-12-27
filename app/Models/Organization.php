<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name'])]
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory;

    /** @return HasMany<ApplicationClient, $this> */
    public function applicationClients(): HasMany
    {
        return $this->hasMany(ApplicationClient::class);
    }

    /** @return HasMany<resource, $this> */
    public function resources(): HasMany
    {
        return $this->hasMany(Resource::class);
    }
}
