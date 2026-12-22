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
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('form_key', 191);
            $table->string('field_path', 191);
            $table->string('channel', 16);
            $table->char('target_hash', 64);
            $table->string('target_hint', 64);
            $table->char('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts');
            $table->unsignedTinyInteger('send_count')->default(1);
            $table->timestamp('last_sent_at');
            $table->timestamp('expires_at')->index();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->string('submission_id', 26)->nullable()->index();
            $table->char('context_fingerprint', 64);
            $table->char('session_hash', 64)->nullable()->index();
            $table->char('ip_hash', 32)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'form_key', 'field_path', 'target_hash'], 'fb_verifications_lookup_idx');
            $table->index(['tenant_id', 'channel', 'target_hash'], 'fb_verifications_target_idx');
            $table->index(['consumed_at', 'created_at'], 'fb_verifications_prune_idx');
            $table->index('created_at', 'fb_verifications_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.verification.table', 'form_verifications');

        return is_string($table) && $table !== '' ? $table : 'form_verifications';
    }
};
