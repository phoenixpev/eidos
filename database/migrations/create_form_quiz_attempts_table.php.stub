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
            // ScopeHash::make($tenantId, $formKey, $respondentKey, (string) $attemptNumber).
            $table->char('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('form_key', 191);
            $table->string('form_class', 191);
            $table->unsignedInteger('form_version')->default(1);
            $table->char('schema_hash', 64)->index();
            $table->string('respondent_type', 255)->nullable();
            $table->string('respondent_id', 64)->nullable();
            $table->string('respondent_key', 128)->index();
            $table->unsignedSmallInteger('attempt_number');
            $table->unsignedInteger('seed');
            $table->json('drawn_questions');
            // Encrypted JSON at rest by the application layer.
            $table->text('locked_answers')->nullable();
            $table->string('status', 16);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('graded_at')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->decimal('score_raw', 10, 2)->nullable();
            $table->decimal('score_max', 10, 2)->nullable();
            $table->decimal('score_percent', 6, 2)->nullable();
            $table->boolean('passed')->nullable();
            $table->json('question_results')->nullable();
            $table->ulid('submission_id')->nullable()->index();
            $table->timestamps();

            $table->index(['form_key', 'status'], 'fb_quiz_att_form_status_idx');
            $table->index(['tenant_id', 'form_key', 'respondent_key'], 'fb_quiz_att_tenant_resp_idx');
            $table->index(['status', 'updated_at'], 'fb_quiz_att_status_upd_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.quiz.attempts_table', 'form_quiz_attempts');

        return is_string($table) && $table !== '' ? $table : 'form_quiz_attempts';
    }
};
