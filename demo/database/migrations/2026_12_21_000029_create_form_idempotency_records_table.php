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
            // ScopeHash::make($tenantId, $formKey, $idempotencyKey).
            $table->char('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('form_key', 150);
            $table->string('idempotency_key', 80);
            $table->string('token_id', 26)->nullable()->index();
            $table->string('owner_key', 100);
            $table->char('fingerprint', 64);
            $table->string('status', 16);
            $table->unsignedSmallInteger('response_status')->nullable();
            // Encrypted JSON at rest by the application layer.
            $table->longText('response_body')->nullable();
            $table->string('submission_id', 26)->nullable()->index();
            $table->string('source', 16)->default('online');
            $table->string('client_item_id', 36)->nullable();
            $table->timestamp('client_captured_at')->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->index(['tenant_id', 'owner_key'], 'fb_idemp_tenant_owner_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.security.idempotency_table', 'form_idempotency_records');

        return is_string($table) && $table !== '' ? $table : 'form_idempotency_records';
    }
};
