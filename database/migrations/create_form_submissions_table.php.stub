<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = $this->tableName();
        $connection = Schema::getConnection();
        $driver = $connection->getDriverName();

        Schema::create($tableName, static function (Blueprint $table) use ($driver): void {
            $table->ulid('id')->primary();
            $table->string('tenant_id', 64)->nullable()->index();
            // Intentional global-unique exception per E01/Reconciliation; lookups still filter by tenant_id.
            $table->string('reference', 32)->unique();
            $table->string('form_key', 191);
            $table->string('form_class', 255)->nullable();
            $table->unsignedInteger('form_version');
            $table->char('schema_hash', 64)->index();
            $table->string('status', 32)->default('submitted');
            $table->string('processing_status', 16);
            $table->string('workflow', 64)->nullable();
            $table->string('workflow_stage', 64)->nullable();
            $table->unsignedSmallInteger('workflow_round')->default(1);
            $table->json('workflow_state')->nullable();
            $table->timestamp('stage_entered_at')->nullable();
            $table->timestamp('stage_due_at')->nullable()->index();
            $table->timestamp('sla_breached_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('submitter_type', 255)->nullable();
            $table->string('submitter_id', 64)->nullable();
            $table->text('guest_email')->nullable();
            $table->char('guest_email_hash', 64)->nullable()->index();
            $table->string('subject_type', 255)->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->longText('payload')->nullable();
            $table->longText('display_snapshot')->nullable();
            $table->json('index_data')->nullable();
            $table->text('search_text')->nullable();
            $table->string('locale', 12)->nullable();
            $table->string('idempotency_key', 80)->nullable()->unique();
            $table->json('meta')->nullable();
            $table->timestamp('release_at')->nullable();
            $table->timestamp('submitted_at', 6);
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('editable_until')->nullable();
            $table->unsignedInteger('edit_token_version')->default(1);
            $table->unsignedSmallInteger('edit_count')->default(0);
            $table->timestamp('last_edited_at')->nullable();
            $table->unsignedInteger('lock_version')->default(0);
            $table->boolean('transient')->default(false);
            $table->timestamp('anonymised_at')->nullable();
            $table->timestamp('retention_due_at')->nullable()->index();
            $table->json('privacy_purged_fields')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'form_key', 'submitted_at'], 'fb_submissions_inbox_idx');
            $table->index(['tenant_id', 'form_key', 'status', 'submitted_at'], 'fb_submissions_status_idx');
            $table->index(['processing_status', 'release_at'], 'fb_submissions_proc_idx');
            $table->index(['submitter_type', 'submitter_id'], 'fb_submissions_submitter_idx');
            $table->index(['transient', 'submitted_at'], 'fb_submissions_transient_idx');

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $table->fullText('search_text', 'fb_submissions_search_ft');
            }
        });

        if ($driver === 'pgsql') {
            $pgConfig = $this->postgresSearchConfig();
            $grammar = $connection->getQueryGrammar();

            $connection->statement(sprintf(
                "CREATE INDEX IF NOT EXISTS %s ON %s USING GIN (to_tsvector('%s', %s))",
                $grammar->wrap('fb_submissions_search_ft'),
                $grammar->wrapTable($tableName),
                $pgConfig,
                $grammar->wrap('search_text'),
            ));
        }
    }

    public function down(): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'pgsql') {
            $wrappedIndex = $connection->getQueryGrammar()->wrap('fb_submissions_search_ft');
            $connection->statement(sprintf('DROP INDEX IF EXISTS %s', $wrappedIndex));
        }

        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        $table = config('form-builder.submissions.table', 'form_submissions');

        return is_string($table) && $table !== '' ? $table : 'form_submissions';
    }

    private function postgresSearchConfig(): string
    {
        $config = config('form-builder.submissions.search.postgres_config', 'simple');

        if ($config === null) {
            return 'simple';
        }

        if (! is_string($config) || preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $config) !== 1) {
            throw new InvalidArgumentException(
                'Configured form-builder.submissions.search.postgres_config must be a valid lowercase PostgreSQL text search configuration identifier.',
            );
        }

        return $config;
    }
};
