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
            // ScopeHash::make($tenantId, $formKey, $ownerType, $ownerId).
            $table->char('scope_hash', 64)->unique('fb_flt_pdef_scope_uniq');
            $table->string('tenant_id', 64)->nullable()->index('fb_flt_pdef_tenant_idx');
            $table->string('form_key', 150);
            $table->string('owner_type', 255);
            $table->string('owner_id', 64);
            $table->string('preset_ref', 160)->nullable();
            $table->timestamps();

            $table->index(['owner_type', 'owner_id'], 'fb_flt_pdef_owner_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.filter_presets.defaults_table', 'form_filter_preset_defaults');

        return is_string($table) && $table !== '' ? $table : 'form_filter_preset_defaults';
    }
};
