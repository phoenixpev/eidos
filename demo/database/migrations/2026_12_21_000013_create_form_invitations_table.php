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
            // ScopeHash::make($tenantId, $formKey, 'invite', $emailHash).
            $table->char('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable();
            $table->string('form_key', 191);
            // Encrypted at rest by the application layer.
            $table->text('email');
            $table->char('email_hash', 64)->index();
            // Encrypted at rest by the application layer.
            $table->text('name')->nullable();
            // Encrypted JSON at rest by the application layer.
            $table->text('attributes')->nullable();
            $table->char('token_hash', 64)->unique();
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('max_submissions')->default(1);
            $table->unsignedSmallInteger('submissions_count')->default(0);
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('last_submitted_at')->nullable();
            $table->string('last_submission_id', 26)->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->unsignedSmallInteger('send_count')->default(0);
            $table->string('invited_by_type', 255)->nullable();
            $table->string('invited_by_id', 64)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['form_key', 'status'], 'fb_invitations_form_status_idx');
            $table->index(['tenant_id', 'form_key'], 'fb_invitations_tenant_form_idx');
            $table->index('created_at', 'fb_invitations_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.access.invitations.table', 'form_invitations');

        return is_string($table) && $table !== '' ? $table : 'form_invitations';
    }
};
