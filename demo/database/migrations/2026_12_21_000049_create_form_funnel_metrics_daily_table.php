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
            // ScopeHash::make($tenantId, $formKey, json_encode([(int) $formVersion, $experimentKey, $variant, $step], JSON_THROW_ON_ERROR), $date).
            $table->char('scope_hash', 64)->unique('fb_fnm_daily_scope_uniq');
            $table->string('tenant_id', 64)->nullable()->index('fb_fnm_daily_tenant_idx');
            $table->string('form_key', 150);
            $table->unsignedInteger('form_version');
            $table->string('experiment_key', 100)->default('');
            $table->string('variant', 100)->default('');
            $table->date('date');
            $table->string('step', 150);
            $table->unsignedSmallInteger('position')->default(0);
            $table->unsignedInteger('entered')->default(0);
            $table->unsignedInteger('completed')->default(0);
            $table->unsignedInteger('dropped')->default(0);
            $table->json('duration_histogram')->nullable();
            $table->timestamps();

            $table->index(['form_key', 'date'], 'fb_fnm_daily_form_date_idx');
            $table->index(['tenant_id', 'form_key', 'date'], 'fb_fnm_daily_tenant_form_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.analytics.funnel_metrics_table', 'form_funnel_metrics_daily');

        return is_string($table) && $table !== '' ? $table : 'form_funnel_metrics_daily';
    }
};
