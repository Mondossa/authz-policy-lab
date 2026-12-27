<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ApplicationClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name'])]
class ApplicationClient extends Authenticatable
{
    /** @use HasFactory<ApplicationClientFactory> */
    use HasApiTokens, HasFactory;

    public const string AUTHORIZE_ABILITY = 'authorization:check';

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
