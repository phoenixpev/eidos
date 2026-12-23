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
            $table->string('tenant_id', 64)->nullable()->index('fb_sub_exp_tenant_idx');
            $table->string('form_key', 191)->index('fb_sub_exp_form_idx');
            $table->string('requested_by_type', 255);
            $table->string('requested_by_id', 64);
            $table->string('format', 8);
            $table->json('filters')->nullable();
            $table->json('columns')->nullable();
            $table->json('options')->nullable();
            $table->string('status', 16);
            $table->unsignedInteger('row_count')->nullable();
            $table->unsignedBigInteger('byte_size')->nullable();
            $table->string('disk', 64)->nullable();
            $table->string('path', 1024)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'form_key', 'created_at'], 'fb_sub_exp_tenant_form_idx');
            $table->index(['status', 'expires_at'], 'fb_sub_exp_status_exp_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.submissions.exports_table', 'form_submission_exports');

        return is_string($table) && $table !== '' ? $table : 'form_submission_exports';
    }
};
