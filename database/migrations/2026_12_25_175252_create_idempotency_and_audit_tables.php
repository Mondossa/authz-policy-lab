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
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('The audit migration requires SQLite or PostgreSQL.');
        }

        Schema::create('idempotency_keys', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('operation', 64);
            $table->char('key_hash', 64);
            $table->char('fingerprint', 64);
            $table->unsignedSmallInteger('status');
            $table->json('body')->nullable();
            $table->timestampTz('expires_at');
            $table->unique(['organization_id', 'user_id', 'operation', 'key_hash'], 'idempotency_scope_unique');
            $table->index(['organization_id', 'expires_at']);
        });

        Schema::create('audit_logs', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('sequence');
            $table->string('action', 64);
            $table->unsignedBigInteger('subject_id');
            $table->string('actor_role', 24);
            $table->string('recorded_at', 20);
            $table->char('previous_hash', 64)->nullable();
            $table->char('hash', 64);
            $table->unique(['organization_id', 'sequence']);
        });

        Schema::create('audit_exports', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('through_sequence');
            $table->char('through_hash', 64)->nullable();
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
        });

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER audit_logs_no_replace BEFORE INSERT ON audit_logs WHEN EXISTS (SELECT 1 FROM audit_logs WHERE id = NEW.id OR (organization_id = NEW.organization_id AND sequence = NEW.sequence)) BEGIN SELECT RAISE(ABORT, 'Audit logs are append-only'); END");
            DB::unprepared("CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs BEGIN SELECT RAISE(ABORT, 'Audit logs are append-only'); END");
            DB::unprepared("CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs BEGIN SELECT RAISE(ABORT, 'Audit logs are append-only'); END");

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION reject_audit_log_changes() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Audit logs are append-only' USING ERRCODE = '55000';
            END;
            $$;
            SQL);
        DB::unprepared('CREATE TRIGGER audit_logs_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON audit_logs FOR EACH STATEMENT EXECUTE FUNCTION reject_audit_log_changes()');
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_exports');
        Schema::dropIfExists('audit_logs');

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS reject_audit_log_changes()');
        }

        Schema::dropIfExists('idempotency_keys');
    }
};
