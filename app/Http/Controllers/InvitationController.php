<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\ManageInvitation;
use App\Http\Requests\AcceptInvitationRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class InvitationController extends Controller
{
    public function show(Request $request, int $organizationId, int $invitationId, ManageInvitation $invitations): Response|RedirectResponse
    {
        $invitation = $invitations->pending($organizationId, $invitationId);
        $user = $request->user('web');
        if (! $user && User::query()->whereRaw('lower(email) = ?', [$invitation->email])->exists()) {
            return redirect()->guest(route('login'));
        }
        abort_if($user && strtolower($user->email) !== $invitation->email, 403, 'Sign in with the invited account.');

        return response()->view('invitation', compact('invitation'))->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store');
    }

    public function accept(AcceptInvitationRequest $request, int $organizationId, int $invitationId, ManageInvitation $invitations): RedirectResponse
    {
        $actor = $request->user('web');
        $user = $invitations->accept($organizationId, $invitationId, $actor, $request->validated());
        if (! $actor) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        }

        return to_route('playground.index', status: 303)->with('membership-status', 'Invitation accepted.');
    }
}
