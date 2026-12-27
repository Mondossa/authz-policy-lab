<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\OrganizationRole;
use App\Models\AccessRequest;
use App\Models\Membership;
use App\Tenancy\OrganizationContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;

class SendAccessRequestUpdate implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $organizationId, public int $requestId, public bool $submitted) {}

    public function handle(OrganizationContext $context): void
    {
        if (! SendInvitation::canDeliver()) {
            return;
        }
        $context->run($this->organizationId, function (): void {
            $request = AccessRequest::query()->find($this->requestId);
            if (! $request || $request->cancelled_at || ($this->submitted && $request->decision !== null)) {
                return;
            }

            $recipients = Membership::query()->with('user:id,email');
            if ($this->submitted) {
                $recipients->where('role', OrganizationRole::OrgOwner->value);
            } else {
                $recipients->whereKey($request->membership_id)->where('user_id', $request->user_id)->where('role', OrganizationRole::Member->value);
            }

            $subject = $this->submitted ? 'Access request awaiting review' : 'Access request #'.$request->id.' was '.$request->decision;
            $body = $subject."\n\n".route('playground.access.index', $this->organizationId);
            foreach ($recipients->get() as $recipient) {
                Mail::raw($body, static fn (Message $message) => $message->to($recipient->user->email)->subject($subject));
            }
        });
    }
}
