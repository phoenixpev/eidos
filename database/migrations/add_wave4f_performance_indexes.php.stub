<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->ensureIndex(
            $this->tableName('form-builder.signing.tables.signers', 'form_signing_signers'),
            ['status', 'notified_at'],
            'fb_ss_status_notified_idx',
        );

        $this->ensureIndex(
            $this->tableName('form-builder.ai.log.table', 'form_ai_runs'),
            ['created_at'],
            'fb_ai_runs_created_at_idx',
        );

        $this->ensureIndex(
            $this->tableName('form-builder.security.idempotency_table', 'form_idempotency_records'),
            ['token_id', 'tenant_id', 'form_key'],
            'fb_idem_token_tenant_form_idx',
        );
    }

    public function down(): void
    {
        $this->dropNamedIndex(
            $this->tableName('form-builder.signing.tables.signers', 'form_signing_signers'),
            'fb_ss_status_notified_idx',
        );

        $this->dropNamedIndex(
            $this->tableName('form-builder.ai.log.table', 'form_ai_runs'),
            'fb_ai_runs_created_at_idx',
        );

        $this->dropNamedIndex(
            $this->tableName('form-builder.security.idempotency_table', 'form_idempotency_records'),
            'fb_idem_token_tenant_form_idx',
        );
    }

    /**
     * @param  list<string>  $columns
     */
    private function ensureIndex(string $tableName, array $columns, string $indexName): void
    {
        if (! Schema::hasTable($tableName)) {
            return;
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($tableName, $column)) {
                return;
            }
        }

        if (Schema::hasIndex($tableName, $indexName)) {
            return;
        }

        Schema::table($tableName, static function (Blueprint $table) use ($columns, $indexName): void {
            $table->index($columns, $indexName);
        });
    }

    private function dropNamedIndex(string $tableName, string $indexName): void
    {
        if (! Schema::hasTable($tableName) || ! Schema::hasIndex($tableName, $indexName)) {
            return;
        }

        Schema::table($tableName, static function (Blueprint $table) use ($indexName): void {
            $table->dropIndex($indexName);
        });
    }

    private function tableName(string $configKey, string $default): string
    {
        $table = config($configKey, $default);

        return is_string($table) && $table !== '' ? $table : $default;
    }
};
