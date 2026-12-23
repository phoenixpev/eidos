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
            $table->string('tenant_id', 64)->nullable()->index('fb_draft_rem_tenant_idx');
            $table->string('form_key', 191);
            $table->string('draft_id', 64);
            $table->ulid('guest_resume_id')->nullable()->index('fb_draft_rem_resume_idx');
            $table->char('recipient_hash', 64);
            $table->unsignedTinyInteger('sequence');
            $table->string('status', 16);
            $table->string('skip_reason', 32)->nullable();
            $table->timestamp('due_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['draft_id', 'sequence'], 'fb_draft_rem_draft_seq_uniq');
            $table->index(['status', 'due_at'], 'fb_draft_rem_status_due_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.reminders.table', 'form_draft_reminders');

        return is_string($table) && $table !== '' ? $table : 'form_draft_reminders';
    }
};
