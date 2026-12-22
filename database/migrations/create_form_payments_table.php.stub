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
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('form_key', 191);
            $table->string('form_class', 255);
            $table->string('field_path', 191);
            $table->string('gateway', 32);
            $table->string('gateway_intent_id', 255)->nullable();
            $table->string('status', 32);
            $table->unsignedBigInteger('amount');
            // Lower-case ISO 4217 currency code.
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_refunded')->default(0);
            $table->char('context_hash', 64)->index();
            $table->string('draft_id', 64)->nullable()->index();
            $table->ulid('submission_id')->nullable()->index();
            $table->string('submission_reference', 64)->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->string('return_to', 2048)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->string('last_event_id', 255)->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->boolean('livemode')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'gateway_intent_id'], 'fb_pay_gw_intent_uniq');
            $table->index(['status', 'consumed_at', 'updated_at'], 'fb_pay_orphan_idx');
            $table->index(['tenant_id', 'form_key'], 'fb_pay_tenant_form_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.payments.tables.payments', 'form_payments');

        return is_string($table) && $table !== '' ? $table : 'form_payments';
    }
};
