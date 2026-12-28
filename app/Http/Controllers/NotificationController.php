<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\NotificationInbox;
use Generator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class NotificationController extends Controller
{
    public function __construct(private readonly NotificationInbox $inbox) {}

    public function index(Request $request): Response
    {
        $items = $this->inbox->visible($request->user('web'))
            ->select(['n.*', 'o.name as organization'])
            ->orderByDesc('n.available_at')->orderByDesc('n.id')->paginate(20);

        foreach ($items as $item) {
            $item->read_key = $this->inbox->readKey($request->user('web'), $item->id);
        }

        return response()->view('notifications', compact('items'))->header('Cache-Control', 'private, no-store');
    }

    public function summary(Request $request): JsonResponse
    {
        return response()->json($this->inbox->summary($request->user('web')))->header('Cache-Control', 'private, no-store');
    }

    public function live(Request $request): StreamedResponse
    {
        $user = $request->user('web');
        $revision = $request->query('since');

        return response()->eventStream(function () use ($user, $revision): Generator {
            for ($attempt = 0; $attempt < 6 && ! connection_aborted(); $attempt++) {
                if ($attempt > 0) {
                    sleep(2);
                }
                if ($this->inbox->summary($user)['revision'] !== $revision) {
                    yield 'changed';

                    return;
                }
            }
            yield 'idle';
        }, ['Cache-Control' => 'private, no-store'], endStreamWith: null);
    }

    public function read(Request $request, int $item): RedirectResponse|Response
    {
        $this->inbox->markRead($request->user('web'), $item, $request->header('Idempotency-Key') ?? $request->post('idempotency_key'));

        return $request->expectsJson() ? response()->noContent() : to_route('notifications.index', status: 303);
    }
}
