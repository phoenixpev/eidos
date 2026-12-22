<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $endpointsTable = $this->endpointsTableName();

        Schema::create($this->tableName(), static function (Blueprint $table) use ($endpointsTable): void {
            $table->ulid('id')->primary();
            // ScopeHash::make($tenantId, $endpointId, $idempotencyKey, (string) $replaySeq).
            $table->char('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->ulid('endpoint_id');
            $table->string('endpoint_key', 100);
            $table->string('driver', 50);
            $table->string('form_key', 150)->index();
            $table->unsignedInteger('form_version')->nullable();
            $table->string('submission_id', 26)->nullable()->index();
            $table->string('submission_reference', 64)->nullable()->index();
            $table->string('event', 64);
            $table->char('idempotency_key', 64);
            $table->ulid('replay_of_id')->nullable()->index();
            $table->unsignedInteger('replay_seq')->default(0);
            $table->string('status', 16);
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(8);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->unsignedInteger('last_latency_ms')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->string('last_error_message', 500)->nullable();
            $table->string('external_id', 255)->nullable();
            $table->boolean('outcome_uncertain')->default(false);
            $table->string('request_method', 8)->default('POST');
            $table->string('request_target', 500);
            $table->json('request_headers')->nullable();
            // Encrypted at rest by the application layer.
            $table->longText('request_body')->nullable();
            $table->char('request_body_sha256', 64);
            $table->unsignedInteger('payload_bytes')->default(0);
            $table->string('triggered_by', 16)->default('system');
            $table->string('triggered_by_type', 255)->nullable();
            $table->string('triggered_by_id', 64)->nullable();
            $table->timestamps();

            $table->foreign('endpoint_id', 'fb_wh_del_ep_fk')
                ->references('id')
                ->on($endpointsTable)
                ->cascadeOnDelete();

            $table->index(['status', 'next_attempt_at'], 'fb_wh_del_status_next_idx');
            $table->index(['endpoint_id', 'status', 'created_at'], 'fb_wh_del_ep_status_idx');
            $table->index(['tenant_id', 'created_at'], 'fb_wh_del_tenant_created_idx');
            $table->index(['form_key', 'created_at'], 'fb_wh_del_form_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.integrations.tables.deliveries', 'form_webhook_deliveries');

        return is_string($table) && $table !== '' ? $table : 'form_webhook_deliveries';
    }

    private function endpointsTableName(): string
    {
        $table = config('form-builder.integrations.tables.endpoints', 'form_destination_endpoints');

        return is_string($table) && $table !== '' ? $table : 'form_destination_endpoints';
    }
};
