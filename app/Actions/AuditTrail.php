<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganizationRole;
use App\Jobs\GenerateAuditExport;
use App\Jobs\VerifyAuditEvent;
use App\Models\AuditExport;
use App\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

class AuditTrail
{
    /** @param array{action: string, conditional: bool, effect: string, resource_id: int, role: string}|null $policyChange */
    public function append(
        int $organizationId,
        OrganizationRole $actorRole,
        string $action,
        int $subjectId,
        ?array $policyChange = null,
    ): void {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Audit appends require an active mutation transaction.');
        }

        $previous = AuditLog::query()->orderByDesc('sequence')->first();
        $event = new AuditLog;
        $event->forceFill([
            'organization_id' => $organizationId,
            'sequence' => ($previous?->sequence ?? 0) + 1,
            'action' => $action,
            'subject_id' => $subjectId,
            'actor_role' => $actorRole->value,
            'recorded_at' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'previous_hash' => $previous?->hash,
            'policy_change' => $policyChange,
        ]);
        $event->hash = $this->digest($event);
        $event->save();

        VerifyAuditEvent::dispatch($organizationId, $event->sequence)->onConnection('audit')->beforeCommit();
    }

    public function requestExport(int $organizationId): AuditExport
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Audit export requests require an active mutation transaction.');
        }

        $latest = AuditLog::query()->orderByDesc('sequence')->first();
        $export = new AuditExport;
        $export->forceFill([
            'organization_id' => $organizationId,
            'through_sequence' => $latest?->sequence ?? 0,
            'through_hash' => $latest?->hash,
        ])->save();

        GenerateAuditExport::dispatch($organizationId, $export->getKey())->onConnection('audit')->beforeCommit();

        return $export;
    }

    public function verify(AuditLog $event, int $expectedSequence, ?string $previousHash): void
    {
        if ((int) $event->sequence !== $expectedSequence
            || $event->previous_hash !== $previousHash
            || ! hash_equals($event->hash, $this->digest($event))
        ) {
            throw new RuntimeException('Audit chain integrity check failed.');
        }
    }

    private function digest(AuditLog $event): string
    {
        return hash('sha256', json_encode($event->chainFields(), JSON_THROW_ON_ERROR));
    }
}
