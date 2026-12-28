<?php

declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('duty_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('resource_id')->constrained()->cascadeOnDelete();
            $table->string('first_action', 100);
            $table->string('second_action', 100);
            $table->string('reason', 500);
            $table->unsignedBigInteger('creator_id');
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'resource_id', 'first_action', 'second_action'], 'duty_pair');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('duty_rules');
    }
};
