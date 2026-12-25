<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class AuditExport extends Model
{
    use BelongsToOrganization;

    public $timestamps = false;

    public function path(): string
    {
        return $this->organization_id.'/'.$this->getKey().'.ndjson';
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'through_sequence' => 'integer',
            'ready_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
        ];
    }
}
