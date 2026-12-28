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
        Schema::table('teams', function (Blueprint $table): void {
            $table->enum('kind', ['team', 'custom_role'])->default('team');
            $table->unique(['organization_id', 'kind', 'normalized']);
            $table->dropUnique(['organization_id', 'normalized']);
        });
    }

    public function down(): void
    {
        if (DB::table('teams')->where('kind', 'custom_role')->exists()) {
            throw new RuntimeException('Remove custom roles before rollback to prevent converting them into admin-managed teams.');
        }
        Schema::table('teams', function (Blueprint $table): void {
            $table->unique(['organization_id', 'normalized']);
            $table->dropUnique(['organization_id', 'kind', 'normalized']);
            $table->dropColumn('kind');
        });
    }
};
