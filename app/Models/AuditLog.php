<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class AuditLog extends Model
{
    use BelongsToOrganization;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Audit logs are append-only.');
        });
        static::deleting(static function (): never {
            throw new LogicException('Audit logs are append-only.');
        });
    }

    /** @return array{organization_id: int, sequence: int, action: string, subject_id: int, actor_role: string, recorded_at: string, previous_hash: ?string, policy_change?: array<string, mixed>} */
    public function chainFields(): array
    {
        $fields = [
            'organization_id' => (int) $this->organization_id,
            'sequence' => (int) $this->sequence,
            'action' => $this->action,
            'subject_id' => (int) $this->subject_id,
            'actor_role' => $this->actor_role,
            'recorded_at' => $this->recorded_at,
            'previous_hash' => $this->previous_hash,
        ];

        $policyChange = $this->policy_change;
        if ($policyChange !== null) {
            ksort($policyChange, SORT_STRING);
            $fields['policy_change'] = $policyChange;
        }

        return $fields;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['policy_change' => 'array'];
    }
}
