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
            $table->string('tenant_id', 64)->nullable()->index('fb_sub_appr_tenant_idx');
            $table->ulid('submission_id');
            $table->string('stage', 64);
            $table->unsignedSmallInteger('round')->default(1);
            $table->string('approver_type', 255);
            $table->string('approver_id', 64);
            $table->string('decision', 16);
            // Encrypted at rest by the application layer.
            $table->text('comment')->nullable();
            $table->timestamp('decided_at');
            $table->timestamps();

            $table->foreign('submission_id', 'fb_sub_appr_sub_fk')
                ->references('id')
                ->on($submissionsTable)
                ->cascadeOnDelete();

            $table->unique(
                ['submission_id', 'stage', 'round', 'approver_type', 'approver_id'],
                'fb_sub_appr_uniq',
            );
            $table->index(['approver_type', 'approver_id', 'decided_at'], 'fb_sub_appr_approver_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.submissions.approvals_table', 'form_submission_approvals');

        return is_string($table) && $table !== '' ? $table : 'form_submission_approvals';
    }

    private function submissionsTableName(): string
    {
        $table = config('form-builder.submissions.table', 'form_submissions');

        return is_string($table) && $table !== '' ? $table : 'form_submissions';
    }
};
