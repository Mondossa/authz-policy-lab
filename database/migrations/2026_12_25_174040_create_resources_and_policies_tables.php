<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('resources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->timestamps();

            $table->unique(['organization_id', 'id']);
        });

        Schema::create('policies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id');
            $table->foreignId('resource_id');
            $table->string('action', 100);
            $table->enum('role', ['org_owner', 'org_admin', 'member', 'auditor', 'viewer']);
            $table->enum('effect', ['allow', 'deny']);
            $table->string('environment')->nullable();
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->boolean('owner_only')->default(false);
            $table->timestamps();

            $table->foreign(['organization_id', 'resource_id'])
                ->references(['organization_id', 'id'])
                ->on('resources')
                ->cascadeOnDelete();
            $table->index(['organization_id', 'resource_id', 'action', 'role']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('policies');
        Schema::dropIfExists('resources');
    }
};
