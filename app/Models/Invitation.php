<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrganizationRole;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\InvitationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;

class Invitation extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<InvitationFactory> */
    use HasFactory;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['role' => OrganizationRole::class, 'expires_at' => 'immutable_datetime'];
    }

    public function acceptanceUrl(): string
    {
        return URL::temporarySignedRoute('invitations.show', $this->expires_at, [$this->organization_id, $this->getKey()]);
    }
}
