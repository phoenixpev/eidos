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
            $table->string('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('form_key', 120);
            $table->string('owner_key', 160);
            $table->string('subject_id', 120)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->string('last_active_step', 120)->nullable();
            $table->string('client_tab_id', 120)->nullable();
            $table->longText('payload');
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->index(['form_key', 'owner_key'], 'fb_autosaves_owner_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.autosave.table', 'form_autosaves');

        return is_string($table) && $table !== '' ? $table : 'form_autosaves';
    }
};
