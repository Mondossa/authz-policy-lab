<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\AuditTrail;
use App\Models\AuditLog;
use App\Tenancy\OrganizationContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class VerifyAuditEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 15;

    public function __construct(public readonly int $organizationId, public readonly int $sequence) {}

    public function handle(OrganizationContext $context, AuditTrail $audit): void
    {
        $context->run($this->organizationId, function () use ($audit): void {
            $event = AuditLog::query()->where('sequence', $this->sequence)->firstOrFail();
            $previous = $this->sequence === 1
                ? null
                : AuditLog::query()->where('sequence', $this->sequence - 1)->firstOrFail();

            $audit->verify($event, $this->sequence, $previous?->hash);
        });
    }
}
