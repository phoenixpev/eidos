<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->tableName(), static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            // ScopeHash::make($tenantId, $formKey, $sessionRef, json_encode([$runKey, $scope], JSON_THROW_ON_ERROR)).
            $table->char('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('form_key', 191);
            $table->unsignedInteger('form_version')->default(1);
            $table->string('session_ref', 128)->index();
            $table->string('run_key', 128);
            $table->string('scope', 191);
            $table->ulid('quiz_attempt_id')->nullable()->index();
            $table->unsignedInteger('duration_seconds');
            $table->decimal('multiplier', 5, 2)->default(1.00);
            $table->string('status', 16);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('deadline_at')->nullable()->index();
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedInteger('paused_seconds')->default(0);
            $table->unsignedSmallInteger('pause_count')->default(0);
            $table->unsignedSmallInteger('extensions_used')->default(0);
            // Encrypted JSON at rest by the application layer.
            $table->longText('committed_values')->nullable();
            $table->timestamps();

            $table->index(['status', 'deadline_at'], 'fb_timed_sess_status_dead_idx');
            $table->index(['tenant_id', 'form_key', 'run_key'], 'fb_timed_sess_tenant_run_idx');
            $table->index('updated_at', 'fb_timed_sess_upd_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.timers.table', 'form_timed_sessions');

        return is_string($table) && $table !== '' ? $table : 'form_timed_sessions';
    }
};
