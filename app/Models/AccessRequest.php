<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\AccessRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccessRequest extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<AccessRequestFactory> */
    use HasFactory;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'decided_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function status(): string
    {
        return match (true) {
            $this->cancelled_at !== null => 'Cancelled',
            $this->decision === null => 'Pending',
            $this->decision === 'rejected' => 'Rejected',
            $this->expires_at?->isFuture() => 'Approved',
            default => 'Expired',
        };
    }

    /** @return Builder<AccessRequest> */
    public static function outstanding(): Builder
    {
        return self::query()->whereNull('cancelled_at')
            ->where(static function (Builder $query): void {
                $query->whereNull('decision')->orWhere('expires_at', '>', now());
            });
    }
}
