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
            $table->string('draft_id', 64)->index();
            // Encrypted at rest by the application layer.
            $table->text('email');
            $table->char('email_hash', 64)->index();
            $table->string('return_url', 2048);
            $table->char('selector', 22)->nullable()->unique();
            $table->char('verifier_hash', 64)->nullable();
            $table->timestamp('token_issued_at')->nullable();
            $table->unsignedInteger('binding_version')->default(0);
            $table->timestamp('reminder_consent_at')->nullable();
            $table->string('client_timezone', 64)->nullable();
            $table->unsignedSmallInteger('sends_count')->default(0);
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('last_resumed_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'form_key', 'email_hash'], 'fb_guest_resumes_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.guest_resume.table', 'form_guest_resumes');

        return is_string($table) && $table !== '' ? $table : 'form_guest_resumes';
    }
};
