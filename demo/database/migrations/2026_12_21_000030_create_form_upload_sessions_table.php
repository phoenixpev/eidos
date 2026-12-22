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
            $table->string('protocol', 16);
            $table->string('form_key', 191);
            $table->string('field_path', 191);
            $table->char('owner_key_hash', 64)->index();
            $table->char('context_idempotency_hash', 64);
            $table->string('status', 16);
            $table->string('disk', 64);
            $table->string('path', 1024);
            $table->unsignedBigInteger('upload_length');
            $table->unsignedBigInteger('upload_offset')->default(0);
            $table->unsignedInteger('part_size')->nullable();
            $table->unsignedSmallInteger('part_count')->nullable();
            $table->string('s3_upload_id', 1024)->nullable();
            $table->string('checksum_algorithm', 16)->nullable();
            $table->char('client_sha256', 64)->nullable();
            // Encrypted JSON at rest by the application layer.
            $table->text('metadata');
            $table->ulid('temp_upload_id')->nullable()->index();
            $table->string('error', 255)->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->index(['status', 'expires_at'], 'fb_up_sess_status_exp_idx');
            $table->index(['tenant_id', 'form_key'], 'fb_up_sess_tenant_form_idx');
            $table->index(['owner_key_hash', 'form_key', 'field_path'], 'fb_up_sess_owner_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.resumable_uploads.table', 'form_upload_sessions');

        return is_string($table) && $table !== '' ? $table : 'form_upload_sessions';
    }
};
