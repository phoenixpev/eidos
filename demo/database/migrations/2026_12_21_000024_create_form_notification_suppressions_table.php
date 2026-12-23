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
            // ScopeHash::make($tenantId, 'suppression', $emailHash, $scope).
            $table->char('scope_hash', 64)->unique();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->char('email_hash', 64)->index();
            $table->string('scope', 200);
            $table->string('reason', 16);
            $table->timestamps();

            $table->index(['tenant_id', 'email_hash', 'scope'], 'fb_notif_supp_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.notifications.suppressions_table', 'form_notification_suppressions');

        return is_string($table) && $table !== '' ? $table : 'form_notification_suppressions';
    }
};
