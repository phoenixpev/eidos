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
            $table->string('submission_id', 26)->nullable()->index();
            $table->string('form_key', 191);
            $table->string('rule_key', 64);
            $table->string('trigger', 64);
            $table->string('channel', 32);
            $table->char('recipient_hash', 64)->index();
            $table->string('recipient_display', 255);
            $table->string('category', 16);
            $table->string('status', 16);
            $table->string('skip_reason', 32)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->char('dedupe_key', 64)->unique();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['submission_id', 'created_at'], 'fb_notif_logs_sub_created_idx');
            $table->index(['tenant_id', 'status', 'created_at'], 'fb_notif_logs_tenant_status_idx');
            $table->index('created_at', 'fb_notif_logs_created_at_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.notifications.log_table', 'form_notification_logs');

        return is_string($table) && $table !== '' ? $table : 'form_notification_logs';
    }
};
