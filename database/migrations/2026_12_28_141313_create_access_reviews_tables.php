<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->date('due_on');
            $table->unsignedBigInteger('creator_id');
            $table->string('creator');
            $table->timestampTz('created_at');
            $table->index(['organization_id', 'id']);
        });
        Schema::create('review_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('review_campaigns')->cascadeOnDelete();
            $table->unsignedBigInteger('membership_id');
            $table->unsignedBigInteger('user_id');
            $table->string('person');
            $table->string('role');
            $table->unsignedBigInteger('resource_id');
            $table->string('resource_name');
            $table->string('action');
            $table->text('sources');
            $table->string('status')->default('pending');
            $table->index(['organization_id', 'campaign_id', 'status']);
        });
        Schema::create('review_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('review_campaigns')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('review_items')->cascadeOnDelete();
            $table->unsignedBigInteger('reviewer_id');
            $table->string('reviewer');
            $table->string('decision');
            $table->text('justification');
            $table->timestampTz('created_at');
            $table->index(['organization_id', 'campaign_id', 'id']);
        });
        Schema::create('review_exclusions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained()->cascadeOnDelete();
            $table->foreignId('policy_id')->constrained()->cascadeOnDelete();
            $table->string('action');
            $table->string('role');
            $table->unique(['organization_id', 'membership_id', 'policy_id', 'role', 'action'], 'review_exclusion_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_exclusions');
        Schema::dropIfExists('review_events');
        Schema::dropIfExists('review_items');
        Schema::dropIfExists('review_campaigns');
    }
};
