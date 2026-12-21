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
            $table->string('form_key', 120);
            $table->string('form_class', 255);
            $table->unsignedInteger('form_version')->default(1);
            $table->string('subject_type', 255)->nullable();
            $table->string('subject_id', 120)->nullable();
            $table->string('owner_key', 160);
            $table->string('idempotency_key', 120)->nullable()->index();
            $table->string('ip_hash', 64);
            $table->string('user_agent', 512)->nullable();
            $table->longText('consents');
            $table->timestamp('submitted_at_utc')->index();
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'form_key', 'subject_id', 'submitted_at_utc'], 'fb_consent_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.compliance.consent_table', 'form_consent_snapshots');

        return is_string($table) && $table !== '' ? $table : 'form_consent_snapshots';
    }
};
