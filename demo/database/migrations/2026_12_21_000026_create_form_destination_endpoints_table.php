<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connectionsTable = $this->connectionsTableName();

        Schema::create($this->tableName(), static function (Blueprint $table) use ($connectionsTable): void {
            $table->ulid('id')->primary();
            // ScopeHash::make($tenantId, 'endpoint', $key).
            $table->char('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('key', 100);
            $table->string('driver', 50);
            $table->string('source', 16)->default('config');
            $table->string('form_key', 150)->nullable()->index();
            $table->string('label', 150)->nullable();
            $table->ulid('connection_id')->nullable();
            $table->json('config')->nullable();
            // Encrypted at rest by the application layer.
            $table->text('url')->nullable();
            $table->string('url_host', 255)->nullable();
            // Encrypted at rest by the application layer.
            $table->text('secret')->nullable();
            // Encrypted at rest by the application layer.
            $table->text('previous_secret')->nullable();
            $table->timestamp('previous_secret_expires_at')->nullable();
            $table->boolean('enabled')->default(true);
            $table->string('health', 16)->default('healthy')->index();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('failing_since')->nullable();
            $table->timestamp('circuit_opened_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->string('disabled_reason', 64)->nullable();
            $table->unsignedBigInteger('suppressed_dropped_count')->default(0);
            $table->timestamps();

            $table->foreign('connection_id', 'fb_dest_ep_conn_fk')
                ->references('id')
                ->on($connectionsTable)
                ->nullOnDelete();

            $table->index(['tenant_id', 'driver'], 'fb_dest_ep_tenant_driver_idx');
            $table->index('connection_id', 'fb_dest_ep_conn_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.integrations.tables.endpoints', 'form_destination_endpoints');

        return is_string($table) && $table !== '' ? $table : 'form_destination_endpoints';
    }

    private function connectionsTableName(): string
    {
        $table = config('form-builder.integrations.tables.connections', 'form_destination_connections');

        return is_string($table) && $table !== '' ? $table : 'form_destination_connections';
    }
};
