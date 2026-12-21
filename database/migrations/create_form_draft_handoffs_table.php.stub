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
            $table->uuid('id')->primary();
            $table->string('tenant_id', 64)->nullable();
            $table->uuid('draft_id')->index();
            $table->string('form_key', 120);
            $table->string('subject_id', 120)->nullable();
            $table->string('stage', 64)->nullable();
            $table->string('from_owner_key', 160);
            $table->string('to_owner_key', 160)->nullable();
            $table->string('to_role', 64)->nullable();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'form_key', 'draft_id'], 'fb_handoff_draft_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.drafts.handoff_table', 'form_draft_handoffs');

        return is_string($table) && $table !== '' ? $table : 'form_draft_handoffs';
    }
};
