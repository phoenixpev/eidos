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
            $table->unsignedInteger('version');
            $table->string('status', 32)->default('draft');
            $table->string('schema_hash', 64);
            $table->longText('definition');
            $table->longText('config_overrides')->nullable();
            $table->string('created_by', 120)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'form_key', 'status', 'version'], 'fb_schema_defs_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.schema.table', 'form_schema_definitions');

        return is_string($table) && $table !== '' ? $table : 'form_schema_definitions';
    }
};
