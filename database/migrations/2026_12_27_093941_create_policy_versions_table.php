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
        Schema::create('policy_versions', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('resource_id');
            $table->unsignedBigInteger('policy_id');
            $table->string('change', 20)->default('baseline');
            $table->unsignedBigInteger('restored_from')->nullable();
            $table->json('definition');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['organization_id', 'resource_id', 'id']);
            $table->index(['organization_id', 'policy_id', 'id']);
        });

        DB::table('policies')->chunkById(250, static function ($rows): void {
            $versions = [];
            foreach ($rows as $row) {
                $versions[] = [
                    'organization_id' => $row->organization_id,
                    'resource_id' => $row->resource_id,
                    'policy_id' => $row->id,
                    'definition' => json_encode([
                        'role' => $row->role, 'action' => $row->action, 'effect' => $row->effect,
                        'starts_at' => $row->starts_at, 'ends_at' => $row->ends_at,
                        'environment' => $row->environment, 'owner_only' => (bool) $row->owner_only,
                    ], JSON_THROW_ON_ERROR),
                ];
            }
            DB::table('policy_versions')->insert($versions);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('CREATE TRIGGER policy_versions_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON policy_versions FOR EACH STATEMENT EXECUTE FUNCTION reject_audit_log_changes()');
        } else {
            DB::unprepared("CREATE TRIGGER policy_versions_no_update BEFORE UPDATE ON policy_versions BEGIN SELECT RAISE(ABORT, 'Policy history is append-only'); END");
            DB::unprepared("CREATE TRIGGER policy_versions_no_delete BEFORE DELETE ON policy_versions BEGIN SELECT RAISE(ABORT, 'Policy history is append-only'); END");
            DB::unprepared("CREATE TRIGGER policy_versions_no_replace BEFORE INSERT ON policy_versions WHEN EXISTS (SELECT 1 FROM policy_versions WHERE id = NEW.id) BEGIN SELECT RAISE(ABORT, 'Policy history is append-only'); END");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_versions');
    }
};
