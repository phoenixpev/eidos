<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $envelopesTable = $this->envelopesTableName();

        Schema::create($this->tableName(), static function (Blueprint $table) use ($envelopesTable): void {
            $table->ulid('id')->primary();
            $table->string('tenant_id', 64)->nullable()->index('fb_sign_sgn_tenant_idx');
            $table->ulid('envelope_id');
            $table->string('role', 64);
            $table->unsignedTinyInteger('order')->default(1);
            // Encrypted at rest by the application layer.
            $table->text('name');
            // Encrypted at rest by the application layer.
            $table->text('email');
            $table->char('email_hash', 64)->index('fb_sign_sgn_email_hash_idx');
            $table->string('user_type', 255)->nullable();
            $table->string('user_id', 64)->nullable();
            $table->string('status', 16);
            $table->char('selector', 22)->nullable()->unique('fb_sign_sgn_selector_uniq');
            $table->char('verifier_hash', 64)->nullable();
            $table->timestamp('token_expires_at')->nullable();
            // Encrypted JSON at rest by the application layer.
            $table->longText('field_values')->nullable();
            $table->text('consent_text')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('viewed_at')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            // Encrypted at rest by the application layer.
            $table->text('decline_reason')->nullable();
            // Encrypted full IP or HMAC hash per record_ip setting.
            $table->text('ip')->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->unsignedTinyInteger('reminder_count')->default(0);
            $table->timestamp('last_reminded_at')->nullable();
            $table->timestamps();

            $table->foreign('envelope_id', 'fb_sign_sgn_env_fk')
                ->references('id')
                ->on($envelopesTable)
                ->cascadeOnDelete();

            $table->unique(['envelope_id', 'role'], 'fb_sign_sgn_env_role_uniq');
            $table->index(['user_type', 'user_id'], 'fb_sign_sgn_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.signing.tables.signers', 'form_signing_signers');

        return is_string($table) && $table !== '' ? $table : 'form_signing_signers';
    }

    private function envelopesTableName(): string
    {
        $table = config('form-builder.signing.tables.envelopes', 'form_signing_envelopes');

        return is_string($table) && $table !== '' ? $table : 'form_signing_envelopes';
    }
};
