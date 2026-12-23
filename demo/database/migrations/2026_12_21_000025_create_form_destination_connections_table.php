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
            // ScopeHash::make($tenantId, 'connection', $key).
            $table->char('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('key', 100);
            $table->string('driver', 50);
            $table->string('source', 16)->default('database');
            $table->string('label', 150)->nullable();
            $table->string('auth_type', 32);
            // Encrypted JSON at rest by the application layer.
            $table->longText('credentials')->nullable();
            // Encrypted at rest by the application layer.
            $table->text('access_token')->nullable();
            // Encrypted at rest by the application layer.
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->json('scopes')->nullable();
            $table->json('meta')->nullable();
            $table->string('status', 16)->default('active');
            $table->string('last_error_code', 64)->nullable();
            $table->string('connected_by_type', 255)->nullable();
            $table->string('connected_by_id', 64)->nullable();
            $table->timestamps();

            $table->index(['driver', 'status'], 'fb_dest_conn_driver_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.integrations.tables.connections', 'form_destination_connections');

        return is_string($table) && $table !== '' ? $table : 'form_destination_connections';
    }
};
