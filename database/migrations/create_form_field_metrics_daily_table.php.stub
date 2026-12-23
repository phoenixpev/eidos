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
            // ScopeHash::make($tenantId, $formKey, json_encode([(int) $formVersion, $fieldPath, $experimentKey, $variant], JSON_THROW_ON_ERROR), $date).
            $table->char('scope_hash', 64)->unique('fb_fm_daily_scope_uniq');
            $table->string('tenant_id', 64)->nullable()->index('fb_fm_daily_tenant_idx');
            $table->string('form_key', 150);
            $table->unsignedInteger('form_version');
            $table->string('field_path', 255);
            $table->string('experiment_key', 100)->default('');
            $table->string('variant', 100)->default('');
            $table->date('date');
            $table->unsignedInteger('sessions')->default(0);
            $table->unsignedInteger('focus_count')->default(0);
            $table->unsignedInteger('changes')->default(0);
            $table->unsignedInteger('errors_shown')->default(0);
            $table->unsignedInteger('corrections')->default(0);
            $table->unsignedInteger('abandoned_here')->default(0);
            $table->unsignedInteger('blank_on_submit')->default(0);
            $table->unsignedInteger('submitted_sessions')->default(0);
            $table->unsignedBigInteger('dwell_ms_total')->default(0);
            $table->json('dwell_histogram')->nullable();
            $table->json('error_rules')->nullable();
            $table->timestamps();

            $table->index(['form_key', 'date'], 'fb_fm_daily_form_date_idx');
            $table->index(['tenant_id', 'form_key', 'date'], 'fb_fm_daily_tenant_form_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.analytics.field_metrics_table', 'form_field_metrics_daily');

        return is_string($table) && $table !== '' ? $table : 'form_field_metrics_daily';
    }
};
