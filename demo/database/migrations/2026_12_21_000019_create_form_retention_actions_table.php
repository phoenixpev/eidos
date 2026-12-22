<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $runsTable = $this->runsTableName();

        Schema::create($this->tableName(), static function (Blueprint $table) use ($runsTable): void {
            $table->ulid('id')->primary();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->ulid('run_id');
            $table->string('resource', 100);
            $table->string('form_key', 150)->nullable();
            $table->string('action', 16);
            $table->string('policy_source', 16);
            $table->string('policy_key', 64);
            $table->json('field_paths')->nullable();
            $table->unsignedInteger('record_count');
            // PKs only, zero PII.
            $table->json('record_ids');
            $table->unsignedInteger('files_deleted')->default(0);
            $table->unsignedInteger('file_errors')->default(0);
            $table->timestamps();

            $table->foreign('run_id', 'fb_retention_actions_run_fk')
                ->references('id')
                ->on($runsTable)
                ->cascadeOnDelete();

            $table->index(['run_id', 'resource'], 'fb_retention_actions_run_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.privacy.retention.actions_table', 'form_retention_actions');

        return is_string($table) && $table !== '' ? $table : 'form_retention_actions';
    }

    private function runsTableName(): string
    {
        $table = config('form-builder.privacy.retention.runs_table', 'form_retention_runs');

        return is_string($table) && $table !== '' ? $table : 'form_retention_runs';
    }
};
