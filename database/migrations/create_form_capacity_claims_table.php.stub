<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $poolsTable = $this->poolsTableName();

        Schema::create($this->tableName(), static function (Blueprint $table) use ($poolsTable): void {
            $table->ulid('id')->primary();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->foreignId('pool_id')->constrained($poolsTable, 'id', 'fb_cap_claims_pool_fk')->cascadeOnDelete();
            $table->string('option_value', 191);
            $table->string('claimant_type', 16);
            $table->string('claimant_ref', 191);
            $table->ulid('submission_id')->nullable()->index();
            $table->string('status', 16);
            // true while held, confirmed, or waitlisted; NULL once released so unique index allows re-claiming.
            $table->boolean('active')->nullable();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->string('hold_token', 64)->nullable()->unique();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('waitlist_position')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason', 32)->nullable();
            $table->timestamps();

            $table->unique(['pool_id', 'claimant_ref', 'active'], 'fb_cap_claims_active_uniq');
            $table->index(['pool_id', 'status'], 'fb_cap_claims_pool_status_idx');
            $table->index(['status', 'expires_at'], 'fb_cap_claims_status_exp_idx');
            $table->index(['claimant_ref', 'active'], 'fb_cap_claims_claimant_act_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.capacity.claims_table', 'form_capacity_claims');

        return is_string($table) && $table !== '' ? $table : 'form_capacity_claims';
    }

    private function poolsTableName(): string
    {
        $table = config('form-builder.capacity.pools_table', 'form_capacity_pools');

        return is_string($table) && $table !== '' ? $table : 'form_capacity_pools';
    }
};
