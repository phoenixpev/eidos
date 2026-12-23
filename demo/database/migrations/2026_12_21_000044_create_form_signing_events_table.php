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
            $table->bigIncrements('id');
            $table->string('tenant_id', 64)->nullable()->index('fb_sign_ev_tenant_idx');
            // No DB FK so append-only audit chain survives envelope cleanup/archival.
            $table->ulid('envelope_id');
            $table->ulid('signer_id')->nullable()->index('fb_sign_ev_signer_idx');
            $table->string('type', 32);
            $table->string('actor_label', 255)->nullable();
            // Encrypted full IP or HMAC hash per record_ip setting.
            $table->text('ip')->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->json('meta')->nullable();
            $table->char('prev_hash', 64)->nullable();
            $table->char('hash', 64);
            $table->timestamps();

            $table->index(['envelope_id', 'id'], 'fb_sign_ev_env_id_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.signing.tables.events', 'form_signing_events');

        return is_string($table) && $table !== '' ? $table : 'form_signing_events';
    }
};
