<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addDraftColumns($this->tableName('form-builder.drafts.table', 'form_drafts'));
        $this->addAutosaveColumns($this->tableName('form-builder.autosave.table', 'form_autosaves'));
        $this->addSubmissionLinkColumns(
            $this->tableName('form-builder.revisions.table', 'form_revisions'),
            'fb_revisions_submission_idx',
            'fb_revisions_schema_hash_idx',
        );
        $this->addSubmissionLinkColumns(
            $this->tableName('form-builder.compliance.consent_table', 'form_consent_snapshots'),
            'fb_consent_submission_idx',
            'fb_consent_schema_hash_idx',
        );
    }

    public function down(): void
    {
        $draftsTable = $this->tableName('form-builder.drafts.table', 'form_drafts');
        if (Schema::hasTable($draftsTable)) {
            $this->dropNamedIndexes($draftsTable, [
                'fb_drafts_schema_hash_idx',
                'fb_drafts_last_activity_idx',
            ]);
            // Never drop schema_hash — it shipped in v0.3.0 create_form_drafts_table.php.stub.
            $this->dropAddedColumns($draftsTable, [
                'meta',
                'task_states',
                'resume_url',
                'client_timezone',
                'last_activity_at',
                'encrypted_paths',
            ]);
        }

        $autosavesTable = $this->tableName('form-builder.autosave.table', 'form_autosaves');
        if (Schema::hasTable($autosavesTable)) {
            $this->dropNamedIndexes($autosavesTable, [
                'fb_autosaves_schema_hash_idx',
            ]);
            // Never drop scope_hash — it shipped in v0.3.0 create_form_autosaves_table.php.stub.
            $this->dropAddedColumns($autosavesTable, [
                'schema_hash',
                'meta',
                'task_states',
                'client_timezone',
                'encrypted_paths',
            ]);
        }

        $revisionsTable = $this->tableName('form-builder.revisions.table', 'form_revisions');
        if (Schema::hasTable($revisionsTable)) {
            $this->dropNamedIndexes($revisionsTable, [
                'fb_revisions_submission_idx',
                'fb_revisions_schema_hash_idx',
            ]);
            $this->dropAddedColumns($revisionsTable, [
                'submission_id',
                'schema_hash',
            ]);
        }

        $consentTable = $this->tableName('form-builder.compliance.consent_table', 'form_consent_snapshots');
        if (Schema::hasTable($consentTable)) {
            $this->dropNamedIndexes($consentTable, [
                'fb_consent_submission_idx',
                'fb_consent_schema_hash_idx',
            ]);
            $this->dropAddedColumns($consentTable, [
                'submission_id',
                'schema_hash',
            ]);
        }
    }

    private function addDraftColumns(string $tableName): void
    {
        if (! Schema::hasTable($tableName)) {
            return;
        }

        // schema_hash already exists in v0.3.0 create_form_drafts_table.php.stub.
        $missing = $this->missingColumns($tableName, [
            'meta',
            'task_states',
            'resume_url',
            'client_timezone',
            'last_activity_at',
            'encrypted_paths',
        ]);

        if ($missing !== []) {
            Schema::table($tableName, static function (Blueprint $table) use ($missing): void {
                if (isset($missing['meta'])) {
                    $table->json('meta')->nullable();
                }

                if (isset($missing['task_states'])) {
                    $table->json('task_states')->nullable();
                }

                if (isset($missing['resume_url'])) {
                    $table->text('resume_url')->nullable();
                }

                if (isset($missing['client_timezone'])) {
                    $table->string('client_timezone', 64)->nullable();
                }

                if (isset($missing['last_activity_at'])) {
                    $table->timestamp('last_activity_at')->nullable();
                }

                if (isset($missing['encrypted_paths'])) {
                    $table->json('encrypted_paths')->nullable();
                }
            });
        }

        $this->ensureSingleColumnIndex($tableName, 'schema_hash', 'fb_drafts_schema_hash_idx');
        $this->ensureSingleColumnIndex($tableName, 'last_activity_at', 'fb_drafts_last_activity_idx');
    }

    private function addAutosaveColumns(string $tableName): void
    {
        if (! Schema::hasTable($tableName)) {
            return;
        }

        // scope_hash already exists in v0.3.0 create_form_autosaves_table.php.stub.
        $missing = $this->missingColumns($tableName, [
            'schema_hash',
            'meta',
            'task_states',
            'client_timezone',
            'encrypted_paths',
        ]);

        if ($missing !== []) {
            Schema::table($tableName, static function (Blueprint $table) use ($missing): void {
                if (isset($missing['schema_hash'])) {
                    $table->char('schema_hash', 64)->nullable();
                }

                if (isset($missing['meta'])) {
                    $table->json('meta')->nullable();
                }

                if (isset($missing['task_states'])) {
                    $table->json('task_states')->nullable();
                }

                if (isset($missing['client_timezone'])) {
                    $table->string('client_timezone', 64)->nullable();
                }

                if (isset($missing['encrypted_paths'])) {
                    $table->json('encrypted_paths')->nullable();
                }
            });
        }

        $this->ensureSingleColumnIndex($tableName, 'schema_hash', 'fb_autosaves_schema_hash_idx');
    }

    private function addSubmissionLinkColumns(string $tableName, string $submissionIndex, string $schemaHashIndex): void
    {
        if (! Schema::hasTable($tableName)) {
            return;
        }

        $missing = $this->missingColumns($tableName, [
            'submission_id',
            'schema_hash',
        ]);

        if ($missing !== []) {
            Schema::table($tableName, static function (Blueprint $table) use ($missing): void {
                if (isset($missing['submission_id'])) {
                    $table->string('submission_id', 36)->nullable();
                }

                if (isset($missing['schema_hash'])) {
                    $table->char('schema_hash', 64)->nullable();
                }
            });
        }

        $this->ensureSingleColumnIndex($tableName, 'submission_id', $submissionIndex);
        $this->ensureSingleColumnIndex($tableName, 'schema_hash', $schemaHashIndex);
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, true>
     */
    private function missingColumns(string $tableName, array $columns): array
    {
        $missing = [];
        foreach ($columns as $column) {
            if (! Schema::hasColumn($tableName, $column)) {
                $missing[$column] = true;
            }
        }

        return $missing;
    }

    private function ensureSingleColumnIndex(string $tableName, string $column, string $indexName): void
    {
        if (! Schema::hasColumn($tableName, $column) || Schema::hasIndex($tableName, $indexName)) {
            return;
        }

        Schema::table($tableName, static function (Blueprint $table) use ($column, $indexName): void {
            $table->index($column, $indexName);
        });
    }

    /**
     * @param  list<string>  $indexNames
     */
    private function dropNamedIndexes(string $tableName, array $indexNames): void
    {
        $existing = array_values(array_filter(
            $indexNames,
            static fn (string $indexName): bool => Schema::hasIndex($tableName, $indexName),
        ));

        if ($existing === []) {
            return;
        }

        Schema::table($tableName, static function (Blueprint $table) use ($existing): void {
            foreach ($existing as $indexName) {
                $table->dropIndex($indexName);
            }
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function dropAddedColumns(string $tableName, array $columns): void
    {
        $existing = array_values(array_filter(
            $columns,
            static fn (string $column): bool => Schema::hasColumn($tableName, $column),
        ));

        if ($existing === []) {
            return;
        }

        Schema::table($tableName, static function (Blueprint $table) use ($existing): void {
            $table->dropColumn($existing);
        });
    }

    private function tableName(string $configKey, string $default): string
    {
        $table = config($configKey, $default);

        return is_string($table) && $table !== '' ? $table : $default;
    }
};
