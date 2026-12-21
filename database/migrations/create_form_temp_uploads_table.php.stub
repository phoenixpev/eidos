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
            $table->char('token_hash', 64)->unique();
            $table->string('form_key', 191);
            $table->string('field_path', 191);
            $table->char('owner_key_hash', 64)->index();
            $table->string('status', 16);
            $table->string('transport', 16)->default('multipart_form');
            $table->ulid('upload_session_id')->nullable()->index();
            $table->string('disk', 64);
            $table->string('path', 1024);
            // Encrypted at rest by the application layer.
            $table->text('original_name');
            $table->string('client_mime', 255)->nullable();
            $table->string('detected_mime', 255)->nullable();
            $table->string('extension', 16)->nullable();
            $table->unsignedBigInteger('size');
            $table->char('checksum_sha256', 64)->nullable()->index();
            $table->string('variant', 16)->default('original');
            $table->ulid('derived_from_id')->nullable()->index();
            $table->string('scan_driver', 64)->nullable();
            $table->string('scan_status', 16)->nullable();
            $table->json('scan_signatures')->nullable();
            $table->string('scan_engine_version', 128)->nullable();
            $table->unsignedTinyInteger('scan_attempts')->default(0);
            $table->timestamp('scanned_at')->nullable();
            $table->string('quarantine_disk', 64)->nullable();
            $table->string('quarantine_path', 1024)->nullable();
            $table->timestamp('promoted_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->index(['status', 'expires_at'], 'fb_temp_uploads_status_exp_idx');
            $table->index(['tenant_id', 'form_key', 'field_path'], 'fb_temp_uploads_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.uploads.ledger_table', 'form_temp_uploads');

        return is_string($table) && $table !== '' ? $table : 'form_temp_uploads';
    }
};
