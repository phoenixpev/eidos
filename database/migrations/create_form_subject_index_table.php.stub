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
            // SHA-256 over [$tenantId ?? '', $resource, $recordId, $fieldPath ?? '', $identifierType, $identifierHash].
            $table->char('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('identifier_type', 32);
            $table->char('identifier_hash', 64);
            $table->string('resource', 100);
            $table->string('record_id', 64);
            $table->string('field_path', 255)->nullable();
            $table->string('role', 8);
            $table->unsignedTinyInteger('key_version')->default(1);
            $table->timestamps();

            $table->index(['tenant_id', 'identifier_type', 'identifier_hash'], 'fb_subject_idx_lookup');
            $table->index(['resource', 'record_id'], 'fb_subject_idx_record');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.privacy.blind_index.table', 'form_subject_index');

        return is_string($table) && $table !== '' ? $table : 'form_subject_index';
    }
};
