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
            // ScopeHash::make($tenantId, $formKey, $claimType, $claimHash).
            $table->char('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable();
            $table->string('form_key', 191);
            $table->string('claim_type', 32);
            $table->char('claim_hash', 64)->index();
            $table->string('submission_id', 26)->nullable()->index();
            $table->timestamp('claimed_at');
            $table->timestamps();

            $table->index(['tenant_id', 'form_key', 'claim_type'], 'fb_claims_tenant_form_idx');
            $table->index('claimed_at', 'fb_claims_claimed_at_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.access.one_per_email.table', 'form_submission_claims');

        return is_string($table) && $table !== '' ? $table : 'form_submission_claims';
    }
};
