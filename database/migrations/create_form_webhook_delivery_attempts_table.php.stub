<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $deliveriesTable = $this->deliveriesTableName();

        Schema::create($this->tableName(), static function (Blueprint $table) use ($deliveriesTable): void {
            $table->ulid('id')->primary();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->ulid('delivery_id');
            $table->unsignedSmallInteger('attempt_number');
            $table->timestamp('started_at', 3);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('outcome', 16);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->unsignedInteger('retry_after_seconds')->nullable();
            $table->json('response_headers')->nullable();
            // Encrypted at rest by the application layer.
            $table->text('response_excerpt')->nullable();
            $table->timestamps();

            $table->foreign('delivery_id', 'fb_wh_att_del_fk')
                ->references('id')
                ->on($deliveriesTable)
                ->cascadeOnDelete();

            $table->unique(['delivery_id', 'attempt_number'], 'fb_wh_att_del_num_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.integrations.tables.attempts', 'form_webhook_delivery_attempts');

        return is_string($table) && $table !== '' ? $table : 'form_webhook_delivery_attempts';
    }

    private function deliveriesTableName(): string
    {
        $table = config('form-builder.integrations.tables.deliveries', 'form_webhook_deliveries');

        return is_string($table) && $table !== '' ? $table : 'form_webhook_deliveries';
    }
};
