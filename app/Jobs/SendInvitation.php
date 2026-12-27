<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Invitation;
use App\Tenancy\OrganizationContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class SendInvitation implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $organizationId, public int $invitationId) {}

    public static function canDeliver(): bool
    {
        $driver = config('mail.mailers.'.config('mail.default').'.transport');

        return in_array($driver, ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'sendmail'], true) || ($driver === 'array' && app()->runningUnitTests());
    }

    public function handle(OrganizationContext $context): void
    {
        $context->run($this->organizationId, function (): void {
            $invite = Invitation::query()->where('expires_at', '>', now())->find($this->invitationId);
            if (! $invite) {
                return;
            }
            if (! self::canDeliver()) {
                throw new RuntimeException('Configure a delivery mailer for invitations.');
            }
            $text = "You have been invited to join {$invite->organization->name} as ".str($invite->role->value)->headline().".\n\nReview and accept before {$invite->expires_at->toIso8601String()}:\n".$invite->acceptanceUrl();
            Mail::raw($text, static fn (Message $message) => $message->to($invite->email)->subject('Your Policy Lab invitation'));
        });
    }
}
