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
            $table->string('scope_type', 16);
            $table->string('scope_ref', 150)->nullable();
            $table->json('subject_hashes')->nullable();
            // Encrypted at rest by the application layer.
            $table->text('reason');
            $table->string('placed_by_type', 255)->nullable();
            $table->string('placed_by_id', 64)->nullable();
            $table->timestamp('placed_at');
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('released_at')->nullable()->index();
            $table->string('released_by_type', 255)->nullable();
            $table->string('released_by_id', 64)->nullable();
            // Encrypted at rest by the application layer.
            $table->text('release_note')->nullable();
            $table->timestamps();

            $table->index(['scope_type', 'scope_ref', 'released_at'], 'fb_holds_scope_idx');
            $table->index(['tenant_id', 'released_at'], 'fb_holds_tenant_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.privacy.legal_holds.table', 'form_legal_holds');

        return is_string($table) && $table !== '' ? $table : 'form_legal_holds';
    }
};
