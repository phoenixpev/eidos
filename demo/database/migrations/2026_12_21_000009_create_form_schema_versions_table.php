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
            $table->bigIncrements('id');
            $table->char('schema_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('form_key', 191)->index();
            $table->string('form_class', 255)->nullable();
            $table->unsignedInteger('form_version');
            $table->string('package_version', 32);
            $table->unsignedSmallInteger('format_version')->default(1);
            $table->string('locale', 12);
            $table->longText('compiled_schema');
            $table->unsignedInteger('size_bytes');
            $table->timestamp('first_seen_at');
            $table->timestamps();

            $table->index(['form_key', 'form_version'], 'fb_schema_versions_key_ver_idx');
            $table->index(['first_seen_at', 'id'], 'fb_schema_versions_seen_id_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.schema_history.table', 'form_schema_versions');

        return is_string($table) && $table !== '' ? $table : 'form_schema_versions';
    }
};
