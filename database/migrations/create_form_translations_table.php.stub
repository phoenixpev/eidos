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
            // ScopeHash::make($tenantId, $formKey, $locale, $key).
            $table->char('scope_hash', 64)->unique('fb_trans_scope_uniq');
            $table->string('tenant_id', 64)->nullable()->index('fb_trans_tenant_idx');
            $table->string('form_key', 150);
            $table->string('locale', 32);
            $table->string('key', 255);
            $table->text('value');
            $table->char('source_hash', 64);
            $table->string('status', 16)->default('translated');
            $table->timestamps();

            $table->index(['form_key', 'locale'], 'fb_trans_form_locale_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.i18n.table', 'form_translations');

        return is_string($table) && $table !== '' ? $table : 'form_translations';
    }
};
