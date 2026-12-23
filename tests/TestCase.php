<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests;

use Eidos\Forms\FormBuilderServiceProvider;
use Eidos\Forms\Privacy\Masking\MaskStrategy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            FormBuilderServiceProvider::class,
        ];
    }

    protected function tearDown(): void
    {
        MaskStrategy::flushCustomStrategies();

        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        $config = $app['config'];

        $config->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $config->set('app.debug', true);
        $config->set('app.timezone', 'UTC');

        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        $config->set('cache.default', 'array');
        $config->set('session.driver', 'array');

        $config->set('filesystems.default', 'local');
        $config->set('filesystems.disks.local', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/disks/local'),
        ]);
        $config->set('filesystems.disks.public', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/disks/public'),
        ]);

        $config->set('form-builder.uploads.temp_disk', 'local');
        $config->set('form-builder.uploads.temp_directory', 'form-builder/tmp');
        $config->set('form-builder.drafts.driver', 'database');
        $config->set('form-builder.autosave.driver', 'database');
    }

    protected function defineDatabaseMigrations(): void
    {
        $draftsMigration = require __DIR__.'/../database/migrations/create_form_drafts_table.php.stub';
        $draftsMigration->up();

        $autosavesMigration = require __DIR__.'/../database/migrations/create_form_autosaves_table.php.stub';
        $autosavesMigration->up();

        $revisionsMigration = require __DIR__.'/../database/migrations/create_form_revisions_table.php.stub';
        $revisionsMigration->up();

        $templatesMigration = require __DIR__.'/../database/migrations/create_form_templates_table.php.stub';
        $templatesMigration->up();

        $deferredMigration = require __DIR__.'/../database/migrations/create_form_deferred_submissions_table.php.stub';
        $deferredMigration->up();

        $schemaDefsMigration = require __DIR__.'/../database/migrations/create_form_schema_definitions_table.php.stub';
        $schemaDefsMigration->up();

        $telemetryMigration = require __DIR__.'/../database/migrations/create_form_telemetry_table.php.stub';
        $telemetryMigration->up();

        $quotaMigration = require __DIR__.'/../database/migrations/create_form_quota_counters_table.php.stub';
        $quotaMigration->up();

        $consentMigration = require __DIR__.'/../database/migrations/create_form_consent_snapshots_table.php.stub';
        $consentMigration->up();

        $handoffsMigration = require __DIR__.'/../database/migrations/create_form_draft_handoffs_table.php.stub';
        $handoffsMigration->up();

        $reviewsMigration = require __DIR__.'/../database/migrations/create_form_review_comments_table.php.stub';
        $reviewsMigration->up();

        $partialsMigration = require __DIR__.'/../database/migrations/create_form_partial_submissions_table.php.stub';
        $partialsMigration->up();

        $submissionsMigration = require __DIR__.'/../database/migrations/create_form_submissions_table.php.stub';
        $submissionsMigration->up();

        $schemaVersionsMigration = require __DIR__.'/../database/migrations/create_form_schema_versions_table.php.stub';
        $schemaVersionsMigration->up();

        $tempUploadsMigration = require __DIR__.'/../database/migrations/create_form_temp_uploads_table.php.stub';
        $tempUploadsMigration->up();

        $editionColumnsMigration = require __DIR__.'/../database/migrations/add_edition_columns_to_form_base_tables.php.stub';
        $editionColumnsMigration->up();

        $botStatsMigration = require __DIR__.'/../database/migrations/create_form_bot_detection_stats_table.php.stub';
        $botStatsMigration->up();

        $invitationsMigration = require __DIR__.'/../database/migrations/create_form_invitations_table.php.stub';
        $invitationsMigration->up();

        $claimsMigration = require __DIR__.'/../database/migrations/create_form_submission_claims_table.php.stub';
        $claimsMigration->up();

        $verificationsMigration = require __DIR__.'/../database/migrations/create_form_verifications_table.php.stub';
        $verificationsMigration->up();

        $subjectIndexMigration = require __DIR__.'/../database/migrations/create_form_subject_index_table.php.stub';
        $subjectIndexMigration->up();

        $legalHoldsMigration = require __DIR__.'/../database/migrations/create_form_legal_holds_table.php.stub';
        $legalHoldsMigration->up();

        $retentionRunsMigration = require __DIR__.'/../database/migrations/create_form_retention_runs_table.php.stub';
        $retentionRunsMigration->up();

        $retentionActionsMigration = require __DIR__.'/../database/migrations/create_form_retention_actions_table.php.stub';
        $retentionActionsMigration->up();

        $dsrRequestsMigration = require __DIR__.'/../database/migrations/create_form_dsr_requests_table.php.stub';
        $dsrRequestsMigration->up();

        $fieldAccessLogsMigration = require __DIR__.'/../database/migrations/create_form_field_access_logs_table.php.stub';
        $fieldAccessLogsMigration->up();

        $guestResumesMigration = require __DIR__.'/../database/migrations/create_form_guest_resumes_table.php.stub';
        $guestResumesMigration->up();

        $notificationLogsMigration = require __DIR__.'/../database/migrations/create_form_notification_logs_table.php.stub';
        $notificationLogsMigration->up();

        $notificationSuppressionsMigration = require __DIR__.'/../database/migrations/create_form_notification_suppressions_table.php.stub';
        $notificationSuppressionsMigration->up();

        // Strict FK order: connections MUST precede endpoints, deliveries, and attempts.
        $destinationConnectionsMigration = require __DIR__.'/../database/migrations/create_form_destination_connections_table.php.stub';
        $destinationConnectionsMigration->up();

        $destinationEndpointsMigration = require __DIR__.'/../database/migrations/create_form_destination_endpoints_table.php.stub';
        $destinationEndpointsMigration->up();

        $webhookDeliveriesMigration = require __DIR__.'/../database/migrations/create_form_webhook_deliveries_table.php.stub';
        $webhookDeliveriesMigration->up();

        $webhookDeliveryAttemptsMigration = require __DIR__.'/../database/migrations/create_form_webhook_delivery_attempts_table.php.stub';
        $webhookDeliveryAttemptsMigration->up();

        $idempotencyRecordsMigration = require __DIR__.'/../database/migrations/create_form_idempotency_records_table.php.stub';
        $idempotencyRecordsMigration->up();

        // Wave 4E migrations in strict FK order (000031 capacity_pools BEFORE 000032 capacity_claims).
        $uploadSessionsMigration = require __DIR__.'/../database/migrations/create_form_upload_sessions_table.php.stub';
        $uploadSessionsMigration->up();

        $capacityPoolsMigration = require __DIR__.'/../database/migrations/create_form_capacity_pools_table.php.stub';
        $capacityPoolsMigration->up();

        $capacityClaimsMigration = require __DIR__.'/../database/migrations/create_form_capacity_claims_table.php.stub';
        $capacityClaimsMigration->up();

        $quizAttemptsMigration = require __DIR__.'/../database/migrations/create_form_quiz_attempts_table.php.stub';
        $quizAttemptsMigration->up();

        $timedSessionsMigration = require __DIR__.'/../database/migrations/create_form_timed_sessions_table.php.stub';
        $timedSessionsMigration->up();

        $paymentsMigration = require __DIR__.'/../database/migrations/create_form_payments_table.php.stub';
        $paymentsMigration->up();

        $paymentEventsMigration = require __DIR__.'/../database/migrations/create_form_payment_events_table.php.stub';
        $paymentEventsMigration->up();

        $this->createFixtureTables();
    }

    private function createFixtureTables(): void
    {
        Schema::create('test_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('role')->default('user');
            $table->string('password')->default('secret');
            $table->timestamps();
        });

        Schema::create('projects', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->integer('budget_cents')->nullable();
            $table->date('launch_date')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('internal_code')->nullable();
            $table->string('conditional_code')->nullable();
            $table->string('attachment_path')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        Schema::create('profiles', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('summary')->nullable();
            $table->string('website')->nullable();
            $table->timestamps();
        });

        Schema::create('line_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('description');
            $table->unsignedInteger('qty')->default(1);
            $table->integer('unit_price_cents')->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('tags', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('project_tag', static function (Blueprint $table): void {
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('tags')->cascadeOnDelete();
            $table->primary(['project_id', 'tag_id']);
        });

        Schema::create('project_members', static function (Blueprint $table): void {
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('test_user_id')->constrained('test_users')->cascadeOnDelete();
            $table->string('role')->default('member');
            $table->unsignedInteger('position')->default(0);
            $table->primary(['project_id', 'test_user_id']);
        });
    }
}
