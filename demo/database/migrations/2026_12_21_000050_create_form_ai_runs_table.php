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
            $table->string('tenant_id', 64)->nullable()->index('fb_ai_runs_tenant_idx');
            $table->string('form_key', 191);
            $table->string('field_path', 255)->nullable();
            $table->string('capability', 16);
            $table->string('driver', 64);
            $table->string('model', 128)->nullable();
            $table->string('status', 16);
            $table->string('error_code', 64)->nullable();
            $table->char('input_hash', 64);
            $table->unsignedInteger('input_chars')->nullable();
            $table->unsignedBigInteger('input_bytes')->nullable();
            $table->json('proposed_paths')->nullable();
            $table->json('applied_paths')->nullable();
            $table->decimal('confidence_avg', 4, 3)->nullable();
            $table->unsignedInteger('latency_ms');
            $table->string('actor_type', 191)->nullable();
            $table->string('actor_id', 191)->nullable();
            // Intentionally no FK constraint so E01 form_submissions stays optional.
            $table->ulid('submission_id')->nullable()->index('fb_ai_runs_sub_idx');
            // Encrypted at rest by the application layer; populated only when log.store_payloads is true.
            $table->longText('payload')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'form_key', 'created_at'], 'fb_ai_runs_tenant_form_idx');
            $table->index(['actor_type', 'actor_id'], 'fb_ai_runs_actor_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.ai.log.table', 'form_ai_runs');

        return is_string($table) && $table !== '' ? $table : 'form_ai_runs';
    }
};
