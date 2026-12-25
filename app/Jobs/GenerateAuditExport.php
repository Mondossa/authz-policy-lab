<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\AuditTrail;
use App\Models\AuditExport;
use App\Models\AuditLog;
use App\Tenancy\OrganizationContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class GenerateAuditExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 15;

    public int $timeout = 90;

    public function __construct(public readonly int $organizationId, public readonly int $exportId) {}

    public function handle(OrganizationContext $context, AuditTrail $audit): void
    {
        $context->run($this->organizationId, function () use ($audit): void {
            DB::transaction(function () use ($audit): void {
                $export = AuditExport::query()->lockForUpdate()->findOrFail($this->exportId);
                if ($export->ready_at !== null) {
                    return;
                }

                $stream = fopen('php://temp', 'w+b');
                if ($stream === false) {
                    throw new RuntimeException('Could not open the audit export stream.');
                }

                try {
                    $sequence = 0;
                    $previousHash = null;
                    $events = AuditLog::query()->where('sequence', '<=', $export->through_sequence)
                        ->lazyById(500, column: 'sequence');

                    foreach ($events as $event) {
                        $audit->verify($event, ++$sequence, $previousHash);
                        $line = json_encode($event->chainFields() + ['hash' => $event->hash], JSON_THROW_ON_ERROR)."\n";
                        if (fwrite($stream, $line) !== strlen($line)) {
                            throw new RuntimeException('Could not write the audit export stream.');
                        }
                        $previousHash = $event->hash;
                    }

                    if ($sequence !== $export->through_sequence || $previousHash !== $export->through_hash) {
                        throw new RuntimeException('The audit export snapshot did not match the verified chain.');
                    }

                    rewind($stream);
                    if (! Storage::disk('audit')->put($export->path(), $stream)) {
                        throw new RuntimeException('Could not save the audit export.');
                    }
                    $export->forceFill(['ready_at' => now(), 'failed_at' => null])->save();
                } finally {
                    fclose($stream);
                }
            });
        });
    }

    public function failed(): void
    {
        app(OrganizationContext::class)->run($this->organizationId, function (): void {
            AuditExport::query()->whereKey($this->exportId)->whereNull('ready_at')->update(['failed_at' => now()]);
        });
    }
}
