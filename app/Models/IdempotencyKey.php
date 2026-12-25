<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class IdempotencyKey extends Model
{
    use BelongsToOrganization;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['body' => 'array', 'expires_at' => 'immutable_datetime', 'status' => 'integer'];
    }
}
