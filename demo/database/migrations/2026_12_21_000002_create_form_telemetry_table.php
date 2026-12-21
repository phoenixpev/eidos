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
            $table->string('tenant_id', 64)->nullable();
            $table->string('form_key', 120);
            $table->unsignedInteger('form_version')->default(1);
            $table->string('event_type', 40);
            $table->string('step_name', 120)->nullable();
            $table->string('field_path', 180)->nullable();
            $table->string('rule_name', 64)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('session_hash', 64)->nullable();
            $table->timestamp('occurred_at')->index();

            $table->index(['tenant_id', 'form_key', 'event_type', 'occurred_at'], 'fb_telemetry_agg_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.telemetry.table', 'form_telemetry');

        return is_string($table) && $table !== '' ? $table : 'form_telemetry';
    }
};
