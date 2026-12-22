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
            $table->string('form_key', 150)->index();
            $table->ulid('submission_id')->nullable()->index();
            $table->string('subject_type', 150)->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->string('field_path', 255)->nullable();
            $table->json('pii_categories');
            $table->string('action', 24);
            $table->unsignedInteger('record_count')->default(1);
            $table->string('viewer_type', 255)->nullable();
            $table->string('viewer_id', 64)->nullable();
            // Encrypted at rest by the application layer.
            $table->text('reason')->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at'], 'fb_access_logs_tenant_idx');
            $table->index(['viewer_type', 'viewer_id', 'created_at'], 'fb_access_logs_viewer_idx');
            $table->index(['subject_type', 'subject_id'], 'fb_access_logs_subject_idx');
            $table->index(['form_key', 'field_path', 'created_at'], 'fb_access_logs_field_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.privacy.access_log.table', 'form_field_access_logs');

        return is_string($table) && $table !== '' ? $table : 'form_field_access_logs';
    }
};
