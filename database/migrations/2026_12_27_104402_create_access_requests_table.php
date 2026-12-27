<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            // Preserve the original identities and resource label after revocation or deletion.
            $table->unsignedBigInteger('membership_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('resource_id');
            $table->string('resource_name');
            $table->string('action', 16);
            $table->unsignedSmallInteger('hours');
            $table->text('justification');
            $table->string('decision', 16)->nullable();
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->text('review_note')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->string('cancellation_reason')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'membership_id', 'resource_id', 'action', 'expires_at'], 'access_grants_lookup');
            $table->index(['organization_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_requests');
    }
};
