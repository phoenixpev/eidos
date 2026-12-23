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
            $table->string('tenant_id', 64)->nullable()->index('fb_sub_trans_tenant_idx');
            $table->ulid('submission_id');
            $table->string('workflow', 64)->nullable();
            $table->string('transition', 64);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->nullable();
            $table->string('stage', 64)->nullable();
            $table->unsignedSmallInteger('round')->default(1);
            $table->string('actor_type', 255)->nullable();
            $table->string('actor_id', 64)->nullable();
            $table->string('actor_label', 255)->nullable();
            // Encrypted at rest by the application layer.
            $table->text('comment')->nullable();
            $table->json('meta')->nullable();
            // updated_at kept for convention; rows are append-only and never updated.
            $table->timestamps();

            $table->foreign('submission_id', 'fb_sub_trans_sub_fk')
                ->references('id')
                ->on($submissionsTable)
                ->cascadeOnDelete();

            $table->index(['submission_id', 'created_at'], 'fb_sub_trans_sub_created_idx');
            $table->index(['tenant_id', 'to_status', 'created_at'], 'fb_sub_trans_tenant_to_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.submissions.transitions_table', 'form_submission_transitions');

        return is_string($table) && $table !== '' ? $table : 'form_submission_transitions';
    }

    private function submissionsTableName(): string
    {
        $table = config('form-builder.submissions.table', 'form_submissions');

        return is_string($table) && $table !== '' ? $table : 'form_submissions';
    }
};
