<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Membership;
use App\Models\User;

class MembershipPolicy
{
    public function view(User $user, Membership $membership): bool
    {
        return Membership::query()
            ->whereKey($membership->getKey())
            ->whereBelongsTo($user)
            ->exists();
    }
}
