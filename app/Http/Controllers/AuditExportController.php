<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\AuditTrail;
use App\Actions\IdempotentMutation;
use App\Http\Requests\CatalogMutationRequest;
use App\Models\AuditExport;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class AuditExportController extends Controller
{
    public function store(
        CatalogMutationRequest $request,
        Organization $organization,
        IdempotentMutation $mutations,
        AuditTrail $audit,
    ): Response {
        /** @var User $user */
        $user = $request->user();

        return $mutations->handle(
            $organization,
            $user,
            $request->ability(),
            $request->operation(),
            $request->idempotencyKey(),
            $request->payloadFingerprint([]),
            static function () use ($organization, $audit): array {
                $export = $audit->requestExport($organization->getKey());

                return [
                    'status' => 202,
                    'body' => ['data' => ['id' => $export->getKey(), 'status' => 'pending']],
                    'subject_id' => $export->getKey(),
                ];
            },
        );
    }

    public function show(Organization $organization, string $exportId): Response
    {
        Gate::authorize('exportAudit', $organization);
        $id = filter_var($exportId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        $export = AuditExport::query()->findOrFail($id);
        if ($export->ready_at === null) {
            return $export->failed_at === null
                ? response()->json(['data' => ['id' => $export->getKey(), 'status' => 'pending']], 202)
                : response()->json(['data' => ['id' => $export->getKey(), 'status' => 'failed']], 503);
        }

        return Storage::disk('audit')->download($export->path(), 'organization-audit-'.$export->getKey().'.ndjson', [
            'Content-Type' => 'application/x-ndjson',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
