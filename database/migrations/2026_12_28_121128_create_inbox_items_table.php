<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('invitation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('access_request_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 32);
            $table->text('message');
            $table->timestampTz('available_at');
            $table->timestampTz('read_at')->nullable();
            $table->index(['user_id', 'available_at', 'id']);
            $table->index('membership_id');
            $table->index('invitation_id');
        });

        DB::table('inbox_items')->insertUsing(
            ['organization_id', 'user_id', 'membership_id', 'access_request_id', 'kind', 'message', 'available_at'],
            DB::table('access_requests as a')
                ->join('memberships as m', 'm.id', '=', 'a.membership_id')
                ->whereColumn('m.organization_id', 'a.organization_id')->whereColumn('m.user_id', 'a.user_id')
                ->where('a.decision', 'approved')->whereNull('a.cancelled_at')->where('a.expires_at', '>', now())
                ->selectRaw("a.organization_id, a.user_id, a.membership_id, a.id, 'expired', 'Temporary ' || a.action || ' access expired for ' || a.resource_name, a.expires_at")
        );

        DB::table('inbox_items')->insertUsing(
            ['organization_id', 'user_id', 'invitation_id', 'kind', 'message', 'available_at'],
            DB::table('invitations as i')->join('users as u', DB::raw('lower(u.email)'), '=', 'i.email')
                ->where('i.expires_at', '>', now())
                ->selectRaw("i.organization_id, u.id, i.id, 'invitation', 'You have a pending invitation.', i.created_at")
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_items');
    }
};
