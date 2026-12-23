<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $submissionsTable = $this->submissionsTableName();

        Schema::create($this->tableName(), static function (Blueprint $table) use ($submissionsTable): void {
            $table->ulid('id')->primary();
            $table->string('tenant_id', 64)->nullable()->index('fb_sign_env_tenant_idx');
            $table->ulid('submission_id');
            // 128 chars accommodates "{key}:closed:{ulid}" rewrite when closing an envelope for replacement.
            $table->string('envelope_key', 128);
            $table->string('status', 16);
            $table->unsignedTinyInteger('current_order')->default(1);
            $table->char('content_hash', 64);
            $table->ulid('frozen_document_id')->nullable()->index('fb_sign_env_frozen_doc_idx');
            $table->ulid('final_document_id')->nullable()->index('fb_sign_env_final_doc_idx');
            $table->ulid('certificate_document_id')->nullable()->index('fb_sign_env_cert_doc_idx');
            $table->timestamp('expires_at')->index('fb_sign_env_expires_idx');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            // Encrypted at rest by the application layer.
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->foreign('submission_id', 'fb_sign_env_sub_fk')
                ->references('id')
                ->on($submissionsTable)
                ->cascadeOnDelete();

            $table->unique(['submission_id', 'envelope_key'], 'fb_sign_env_sub_key_uniq');
            $table->index(['status', 'expires_at'], 'fb_sign_env_status_exp_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.signing.tables.envelopes', 'form_signing_envelopes');

        return is_string($table) && $table !== '' ? $table : 'form_signing_envelopes';
    }

    private function submissionsTableName(): string
    {
        $table = config('form-builder.submissions.table', 'form_submissions');

        return is_string($table) && $table !== '' ? $table : 'form_submissions';
    }
};
