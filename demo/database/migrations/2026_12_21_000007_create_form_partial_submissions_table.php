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
            $table->uuid('id')->primary();
            $table->string('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable();
            $table->string('form_key', 120);
            $table->string('owner_key', 160);
            $table->string('session_hash', 64)->nullable();
            $table->string('last_step', 120)->nullable();
            $table->unsignedInteger('form_version')->default(1);
            $table->longText('payload');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->index(['tenant_id', 'form_key', 'completed_at', 'expires_at'], 'fb_partial_prune_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.partial_capture.table', 'form_partial_submissions');

        return is_string($table) && $table !== '' ? $table : 'form_partial_submissions';
    }
};
