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
            $table->boolean('dry_run');
            $table->string('status', 16);
            $table->string('triggered_by', 16);
            $table->string('triggered_by_type', 255)->nullable();
            $table->string('triggered_by_id', 64)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->json('totals');
            $table->string('error', 500)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'started_at'], 'fb_retention_runs_tenant_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.privacy.retention.runs_table', 'form_retention_runs');

        return is_string($table) && $table !== '' ? $table : 'form_retention_runs';
    }
};
