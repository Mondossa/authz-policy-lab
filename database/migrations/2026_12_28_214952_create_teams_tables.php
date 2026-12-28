<?php

declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('normalized', 150);
            $table->unique(['organization_id', 'normalized']);
            $table->unique(['organization_id', 'id']);
        });
        Schema::create('team_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id');
            $table->foreignId('team_id');
            $table->foreign(['organization_id', 'team_id'])->references(['organization_id', 'id'])->on('teams')->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained()->cascadeOnDelete();
            $table->unique(['team_id', 'membership_id']);
            $table->index(['organization_id', 'membership_id']);
        });
        Schema::create('team_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id');
            $table->foreignId('team_id');
            $table->foreign(['organization_id', 'team_id'])->references(['organization_id', 'id'])->on('teams')->cascadeOnDelete();
            $table->foreignId('resource_id');
            $table->foreign(['organization_id', 'resource_id'])->references(['organization_id', 'id'])->on('resources')->cascadeOnDelete();
            $table->string('action', 100);
            $table->unique(['team_id', 'resource_id', 'action']);
            $table->index(['organization_id', 'resource_id', 'action']);
        });
        Schema::create('review_team_exclusions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_grant_id')->constrained()->cascadeOnDelete();
            $table->unique(['organization_id', 'membership_id', 'team_grant_id'], 'team_review_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_team_exclusions');
        Schema::dropIfExists('team_grants');
        Schema::dropIfExists('team_members');
        Schema::dropIfExists('teams');
    }
};
