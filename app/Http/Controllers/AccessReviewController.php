<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\AccessReviews;
use App\Actions\IdempotentMutation;
use App\Http\Requests\PlaygroundMutationRequest;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class AccessReviewController extends Controller
{
    public function __construct(private readonly AccessReviews $reviews) {}

    public function index(Organization $organization): Response
    {
        Gate::authorize('viewCertifications', $organization);
        $campaigns = $this->reviews->campaigns()->paginate(15);

        return response()->view('playground-reviews', compact('organization', 'campaigns'))->header('Cache-Control', 'private, no-store');
    }

    public function show(Organization $organization, int $campaign): Response
    {
        Gate::authorize('viewCertifications', $organization);

        return response()->view('playground-reviews', compact('organization') + $this->reviews->details($campaign))->header('Cache-Control', 'private, no-store');
    }

    public function preview(Organization $organization, int $campaign, int $item): Response
    {
        Gate::authorize('reviewAccess', $organization);

        return response()->view('playground-certification', compact('organization', 'campaign') + $this->reviews->preview($campaign, $item))->header('Cache-Control', 'private, no-store');
    }

    public function report(Organization $organization, int $campaign): JsonResponse
    {
        Gate::authorize('viewCertifications', $organization);

        return response()->json(['generated_at' => now()->toISOString()] + $this->reviews->details($campaign, true), 200, [
            'Content-Disposition' => 'attachment; filename="access-review-'.$campaign.'.json"',
            'Cache-Control' => 'private, no-store',
        ], JSON_PRETTY_PRINT);
    }

    public function mutate(PlaygroundMutationRequest $request, Organization $organization, IdempotentMutation $mutations): RedirectResponse
    {
        $campaign = $request->route('campaign');
        $item = $request->route('item');
        $operation = $request->operation();
        $fields = $request->validated();
        $mutations->handle($organization, $request->user(), $request->ability(), 'playground.'.$operation, $request->idempotencyKey(), $request->payloadFingerprint([$campaign, $item]), function () use ($campaign, $item, $fields, $request): array {
            $subject = $item ? $this->reviews->decide($request->user(), (int) $campaign, (int) $item, $fields) : $this->reviews->create($request->user(), $fields);

            return ['status' => 204, 'body' => null, 'subject_id' => $subject];
        });

        return ($campaign ? to_route('playground.reviews.show', [$organization, $campaign], 303) : to_route('playground.reviews.index', $organization, 303))->with('review-status', $campaign ? 'Decision recorded.' : 'Campaign created.');
    }
}
