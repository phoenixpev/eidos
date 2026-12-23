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
            $table->string('tenant_id', 64)->nullable()->index('fb_gen_docs_tenant_idx');
            $table->ulid('submission_id')->nullable();
            // No DB FK on envelope_id to avoid circular dependency with form_signing_envelopes.
            $table->ulid('envelope_id')->nullable()->index('fb_gen_docs_envelope_idx');
            $table->string('template_key', 64);
            $table->string('kind', 16)->default('template');
            $table->unsignedSmallInteger('revision')->default(1);
            $table->string('format', 8);
            $table->string('disk', 64)->nullable();
            $table->string('path', 1024)->nullable();
            $table->string('filename', 255);
            $table->string('mime', 127);
            $table->unsignedInteger('size_bytes')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->char('schema_hash', 64)->nullable()->index('fb_gen_docs_schema_hash_idx');
            $table->string('status', 16);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->foreign('submission_id', 'fb_gen_docs_sub_fk')
                ->references('id')
                ->on($submissionsTable)
                ->cascadeOnDelete();

            $table->unique(['submission_id', 'template_key', 'revision'], 'fb_gen_docs_sub_tpl_rev_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.documents.table', 'form_generated_documents');

        return is_string($table) && $table !== '' ? $table : 'form_generated_documents';
    }

    private function submissionsTableName(): string
    {
        $table = config('form-builder.submissions.table', 'form_submissions');

        return is_string($table) && $table !== '' ? $table : 'form_submissions';
    }
};
