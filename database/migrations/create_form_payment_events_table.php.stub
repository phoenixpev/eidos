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
            $table->string('gateway', 32);
            $table->string('event_id', 255);
            $table->string('type', 128);
            $table->ulid('payment_id')->nullable()->index();
            // Encrypted JSON at rest; nullable so 90-day retention nulls payload while retaining audit row.
            $table->text('payload')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'event_id'], 'fb_pay_ev_gw_event_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.payments.tables.events', 'form_payment_events');

        return is_string($table) && $table !== '' ? $table : 'form_payment_events';
    }
};
