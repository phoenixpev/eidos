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
            $table->string('quota_scope', 32);
            $table->string('actor_key', 160)->nullable();
            $table->unsignedBigInteger('submission_count')->default(0);
            $table->unsignedBigInteger('max_submissions')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'form_key', 'quota_scope'], 'fb_quota_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.availability.table', 'form_quota_counters');

        return is_string($table) && $table !== '' ? $table : 'form_quota_counters';
    }
};
