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
            $table->string('tenant_id', 64)->nullable();
            $table->string('type', 16);
            $table->string('status', 24);
            // Encrypted JSON at rest by the application layer.
            $table->longText('subject_identifiers')->nullable();
            $table->json('subject_hashes');
            $table->string('subject_user_type', 255)->nullable();
            $table->string('subject_user_id', 64)->nullable();
            $table->string('verification_method', 32)->nullable();
            // Encrypted at rest by the application layer.
            $table->text('verification_note')->nullable();
            $table->string('verified_by_type', 255)->nullable();
            $table->string('verified_by_id', 64)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('requested_by_type', 255)->nullable();
            $table->string('requested_by_id', 64)->nullable();
            $table->timestamp('received_at');
            $table->timestamp('due_at');
            // Encrypted JSON at rest by the application layer.
            $table->longText('dry_run_report')->nullable();
            $table->char('dry_run_hash', 64)->nullable();
            $table->string('dry_run_by_type', 255)->nullable();
            $table->string('dry_run_by_id', 64)->nullable();
            $table->timestamp('dry_run_at')->nullable();
            $table->string('executed_by_type', 255)->nullable();
            $table->string('executed_by_id', 64)->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->json('result')->nullable();
            $table->string('export_path', 500)->nullable();
            $table->timestamp('export_expires_at')->nullable();
            $table->timestamp('export_downloaded_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            // Encrypted at rest by the application layer.
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status'], 'fb_dsr_tenant_status_idx');
            $table->index(['tenant_id', 'received_at'], 'fb_dsr_tenant_received_idx');
            $table->index(['due_at', 'status'], 'fb_dsr_due_status_idx');
            $table->index(['status', 'completed_at'], 'fb_dsr_status_completed_idx');
            $table->index(['subject_user_type', 'subject_user_id'], 'fb_dsr_subject_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.privacy.dsr.table', 'form_dsr_requests');

        return is_string($table) && $table !== '' ? $table : 'form_dsr_requests';
    }
};
