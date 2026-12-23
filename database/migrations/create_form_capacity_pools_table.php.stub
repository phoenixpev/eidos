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
            // ScopeHash::make($tenantId, 'capacity_pool', $poolKey, $optionValue).
            $table->char('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('pool_key', 191);
            $table->string('option_value', 191);
            $table->unsignedInteger('capacity')->nullable();
            $table->unsignedInteger('confirmed_count')->default(0);
            $table->unsignedInteger('held_count')->default(0);
            $table->unsignedInteger('waitlist_count')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'pool_key', 'option_value'], 'fb_cap_pools_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.capacity.pools_table', 'form_capacity_pools');

        return is_string($table) && $table !== '' ? $table : 'form_capacity_pools';
    }
};
