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
            // ScopeHash::make($tenantId, $formKey, json_encode([$ownerType, $ownerId], JSON_THROW_ON_ERROR), $slug).
            $table->char('scope_hash', 64)->unique('fb_flt_pre_scope_uniq');
            $table->string('tenant_id', 64)->nullable()->index('fb_flt_pre_tenant_idx');
            $table->string('form_key', 150);
            $table->string('owner_type', 255);
            $table->string('owner_id', 64);
            $table->string('name', 120);
            $table->string('slug', 140);
            $table->string('visibility', 16)->default('private');
            $table->json('values');
            // Staleness hint only; intentionally excluded from SchemaArchive::registerReferenceTable().
            $table->char('schema_hash', 64)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'form_key', 'visibility'], 'fb_flt_pre_vis_idx');
            $table->index(['owner_type', 'owner_id'], 'fb_flt_pre_owner_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.filter_presets.table', 'form_filter_presets');

        return is_string($table) && $table !== '' ? $table : 'form_filter_presets';
    }
};
