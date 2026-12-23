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
            $table->string('tenant_id', 64)->nullable();
            // SHA-256 over tenant|form_key|detector|action|endpoint|decision|observed|score_bucket|reason|period_start.
            $table->char('bucket_key', 64)->unique();
            $table->string('form_key', 191);
            $table->string('detector', 64);
            $table->string('driver', 32);
            $table->string('action', 100)->nullable();
            $table->string('endpoint', 32);
            $table->string('decision', 16);
            $table->boolean('observed')->default(false);
            $table->unsignedTinyInteger('score_bucket')->nullable();
            $table->string('reason', 64)->nullable();
            $table->timestamp('period_start');
            $table->unsignedInteger('count')->default(0);
            $table->timestamps();

            $table->index('period_start', 'fb_bot_stats_period_idx');
            $table->index(['form_key', 'period_start'], 'fb_bot_stats_form_period_idx');
            $table->index(['tenant_id', 'period_start'], 'fb_bot_stats_tenant_period_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.bot_detection.telemetry.table', 'form_bot_detection_stats');

        return is_string($table) && $table !== '' ? $table : 'form_bot_detection_stats';
    }
};
