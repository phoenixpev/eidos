<?php

declare(strict_types=1);

namespace Eidos\Forms;

use Eidos\Forms\Availability\AvailabilityGuard;
use Eidos\Forms\Broadcasting\PresenceChannelAuthorizer;
use Eidos\Forms\Caching\SchemaCache;
use Eidos\Forms\Collaboration\DraftHandoffStore;
use Eidos\Forms\Collaboration\ReviewCommentStore;
use Eidos\Forms\Commands\ArchiveSchemasCommand;
use Eidos\Forms\Commands\CheckFormsCommand;
use Eidos\Forms\Commands\ExportSchemaCommand;
use Eidos\Forms\Commands\GenerateTypesCommand;
use Eidos\Forms\Commands\MakeFormCommand;
use Eidos\Forms\Commands\MakeFormFieldCommand;
use Eidos\Forms\Commands\MakeOptionProviderCommand;
use Eidos\Forms\Commands\McpManifestCommand;
use Eidos\Forms\Commands\PruneDraftsCommand;
use Eidos\Forms\Commands\PruneSchemaVersionsCommand;
use Eidos\Forms\Commands\PruneSubmissionsCommand;
use Eidos\Forms\Commands\PruneTelemetryCommand;
use Eidos\Forms\Commands\PruneUploadsCommand;
use Eidos\Forms\Commands\PublishComponentCommand;
use Eidos\Forms\Commands\QuarantineCommand;
use Eidos\Forms\Commands\ScannerHealthCommand;
use Eidos\Forms\Compliance\ConsentSnapshotRecorder;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Contracts\FeatureFlagResolverContract;
use Eidos\Forms\Contracts\FormPluginContract;
use Eidos\Forms\Contracts\ReferenceGeneratorContract;
use Eidos\Forms\Contracts\SchemaArchiveContract;
use Eidos\Forms\Contracts\TempUploadRepositoryContract;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Destination\DestinationManager;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Pdf\PdfManager;
use Eidos\Forms\Drivers\Schema\SchemaDefinitionHydrator;
use Eidos\Forms\Drivers\Schema\SchemaManager;
use Eidos\Forms\Drivers\Spam\SpamManager;
use Eidos\Forms\Drivers\Telemetry\TelemetryManager;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Export\FormHtmlRenderer;
use Eidos\Forms\Export\JsonSchemaExporter;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Mcp\McpDraftTool;
use Eidos\Forms\Mcp\McpFormServer;
use Eidos\Forms\Mcp\McpToolRegistry;
use Eidos\Forms\Persistence\DeferredSubmissionStore;
use Eidos\Forms\Persistence\DtoHydrator;
use Eidos\Forms\Persistence\EloquentPersister;
use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\Persistence\IdempotencyStore;
use Eidos\Forms\Persistence\Media\MediaAdapterManager;
use Eidos\Forms\Persistence\MediaPromotionCoordinator;
use Eidos\Forms\Persistence\OptimisticLockGuard;
use Eidos\Forms\Persistence\PartialSubmissionStore;
use Eidos\Forms\Persistence\RevisionStore;
use Eidos\Forms\Persistence\TemplateStore;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Pipelines\SubmissionPipeline;
use Eidos\Forms\Plugins\PluginRegistry;
use Eidos\Forms\Scanning\FileScannerManager;
use Eidos\Forms\Scanning\ScanCoordinator;
use Eidos\Forms\Schema\History\SchemaArchive;
use Eidos\Forms\Security\FormLogRedactionTap;
use Eidos\Forms\Security\InertiaHistoryEncryptor;
use Eidos\Forms\Security\RedactingLogProcessor;
use Eidos\Forms\Security\SpamGuard;
use Eidos\Forms\Submissions\RandomReferenceGenerator;
use Eidos\Forms\Submissions\SubmissionIndexer;
use Eidos\Forms\Submissions\SubmissionStore;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\FeatureFlagGate;
use Eidos\Forms\Support\FormLinter;
use Eidos\Forms\Support\HtmlSanitizer;
use Eidos\Forms\Support\ImageProcessor;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Support\PennantFeatureFlagResolver;
use Eidos\Forms\Support\SchemaDefinitionResolver;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Support\WebhookUrlGuard;
use Eidos\Forms\Testing\FakeDataGenerator;
use Eidos\Forms\Validation\FormValidator;
use Eidos\Forms\Validation\SoftValidator;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Manager;
use Illuminate\Support\ServiceProvider;

final class FormBuilderServiceProvider extends ServiceProvider
{
    /** @var array<string, string> */
    private const DEFAULT_RATE_LIMITS = [
        'options' => '120,1',
        'validate' => '60,1',
        'autosave' => '60,1',
        'drafts' => '60,1',
        'uploads' => '30,1',
        'upload-status' => '120,1',
        'templates' => '60,1',
        'revisions' => '60,1',
        'pdf' => '15,1',
        'telemetry' => '120,1',
        'guest' => '30,1',
        'reviews' => '60,1',
        'mcp' => '60,1',
        'context-refresh' => '30,1',
        'admin' => '60,1',
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/form-builder.php', 'form-builder');

        $this->app->bind(TenantResolverContract::class, static function (Application $app): TenantResolverContract {
            $config = $app->bound('config') ? $app->make('config') : null;
            $resolverClass = $config instanceof ConfigRepository
                ? $config->get('form-builder.tenancy.resolver', NullTenantResolver::class)
                : NullTenantResolver::class;

            if ($resolverClass === null || $resolverClass === '') {
                return new NullTenantResolver;
            }

            if (! is_string($resolverClass) || ! class_exists($resolverClass) || ! is_a($resolverClass, TenantResolverContract::class, true)) {
                throw new \InvalidArgumentException('Configured form-builder.tenancy.resolver must be a class-string implementing '.TenantResolverContract::class.'.');
            }

            $resolver = $app->make($resolverClass);
            if (! $resolver instanceof TenantResolverContract) {
                throw new \InvalidArgumentException('Configured form-builder.tenancy.resolver must implement '.TenantResolverContract::class.'.');
            }

            return $resolver;
        });

        $this->app->singleton(
            TenantContext::class,
            static fn (Application $app): TenantContext => new TenantContext($app),
        );

        $this->app->singleton(
            FormBuilderRegistry::class,
            static fn (Application $app): FormBuilderRegistry => new FormBuilderRegistry($app),
        );

        $this->app->singleton(
            PluginRegistry::class,
            static fn (Application $app): PluginRegistry => new PluginRegistry($app),
        );

        $this->app->scoped(
            SchemaDefinitionHydrator::class,
            static function (Application $app): SchemaDefinitionHydrator {
                $config = $app->bound('config') ? $app->make('config') : null;
                $allowedRelationships = $config instanceof ConfigRepository
                    ? self::readStringList($config->get('form-builder.schema.allowed_relationships', []))
                    : [];
                $allowedDisks = $config instanceof ConfigRepository
                    ? self::readStringList($config->get('form-builder.schema.allowed_disks', []))
                    : [];

                return new SchemaDefinitionHydrator(
                    registry: $app->make(FormBuilderRegistry::class),
                    allowedRelationships: $allowedRelationships,
                    allowedDisks: $allowedDisks,
                );
            },
        );

        $this->bindScopedManager(
            SchemaManager::class,
            static fn (Application $app): SchemaManager => new SchemaManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getSchemaDrivers(),
        );

        $this->app->scoped(
            SchemaDefinitionResolver::class,
            static fn (Application $app): SchemaDefinitionResolver => new SchemaDefinitionResolver(
                $app->make(SchemaManager::class),
            ),
        );

        $this->app->scoped(
            SchemaCache::class,
            static function (Application $app): SchemaCache {
                $config = $app->bound('config') ? $app->make('config') : null;

                return new SchemaCache(
                    cacheFactory: $app->make('cache'),
                    config: $config instanceof ConfigRepository ? $config : null,
                );
            },
        );

        $this->app->bind(FeatureFlagResolverContract::class, static function (Application $app): FeatureFlagResolverContract {
            $config = $app->bound('config') ? $app->make('config') : null;
            $resolverClass = $config instanceof ConfigRepository
                ? $config->get('form-builder.features.resolver', PennantFeatureFlagResolver::class)
                : PennantFeatureFlagResolver::class;

            if ($resolverClass === null || $resolverClass === '') {
                return new PennantFeatureFlagResolver($app);
            }

            if (! is_string($resolverClass) || ! class_exists($resolverClass) || ! is_a($resolverClass, FeatureFlagResolverContract::class, true)) {
                throw new \InvalidArgumentException('Configured form-builder.features.resolver must be a class-string implementing '.FeatureFlagResolverContract::class.'.');
            }

            $resolver = $app->make($resolverClass);
            if (! $resolver instanceof FeatureFlagResolverContract) {
                throw new \InvalidArgumentException('Configured form-builder.features.resolver must implement '.FeatureFlagResolverContract::class.'.');
            }

            return $resolver;
        });

        $this->app->scoped(
            FeatureFlagGate::class,
            static fn (Application $app): FeatureFlagGate => new FeatureFlagGate(
                $app->make(FeatureFlagResolverContract::class),
            ),
        );

        $this->app->singleton(
            InertiaHistoryEncryptor::class,
            static fn (Application $app): InertiaHistoryEncryptor => new InertiaHistoryEncryptor($app),
        );

        $this->app->scoped(
            RedactingLogProcessor::class,
            static fn (): RedactingLogProcessor => new RedactingLogProcessor,
        );

        $this->app->scoped(
            FormLogRedactionTap::class,
            static fn (): FormLogRedactionTap => new FormLogRedactionTap,
        );

        $this->bindScopedManager(
            SpamManager::class,
            static fn (Application $app): SpamManager => new SpamManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getSpamDrivers(),
        );

        $this->app->scoped(
            SpamGuard::class,
            static fn (Application $app): SpamGuard => new SpamGuard(
                $app->make(SpamManager::class),
            ),
        );

        $this->bindScopedManager(
            PdfManager::class,
            static fn (Application $app): PdfManager => new PdfManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getPdfDrivers(),
        );

        $this->app->singleton(FormHtmlRenderer::class);

        $this->bindScopedManager(
            TelemetryManager::class,
            static fn (Application $app): TelemetryManager => new TelemetryManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getTelemetryDrivers(),
        );

        $this->app->singleton(
            SchemaSerializer::class,
            static fn (Application $app): SchemaSerializer => new SchemaSerializer($app),
        );

        $this->app->singleton(JsonSchemaExporter::class);

        $this->app->singleton(
            FormLinter::class,
            static fn (Application $app): FormLinter => new FormLinter(
                $app->make(FormulaParser::class),
            ),
        );

        $this->app->singleton(
            FakeDataGenerator::class,
            static fn (Application $app): FakeDataGenerator => new FakeDataGenerator($app),
        );

        $this->app->singleton(
            ContextSigner::class,
            static fn (): ContextSigner => new ContextSigner,
        );

        $this->app->singleton(FormulaParser::class);

        $this->app->singleton(
            FormulaEvaluator::class,
            static fn (Application $app): FormulaEvaluator => new FormulaEvaluator(
                $app->make(FormulaParser::class),
            ),
        );

        $this->app->singleton(
            SoftValidator::class,
            static fn (Application $app): SoftValidator => new SoftValidator(
                container: $app,
            ),
        );

        $this->app->singleton(
            FormValidator::class,
            static fn (Application $app): FormValidator => new FormValidator(
                container: $app,
                formulaParser: $app->make(FormulaParser::class),
                formulaEvaluator: $app->make(FormulaEvaluator::class),
                softValidator: $app->make(SoftValidator::class),
            ),
        );

        $this->bindScopedManager(
            DraftManager::class,
            static fn (Application $app): DraftManager => new DraftManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getDraftDrivers(),
        );

        $this->bindScopedManager(
            AutosaveManager::class,
            static fn (Application $app): AutosaveManager => new AutosaveManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getAutosaveDrivers(),
        );

        $this->app->scoped(
            FormTransactionManager::class,
            static function (Application $app): FormTransactionManager {
                $db = $app->bound('db') ? $app->make('db') : null;

                return new FormTransactionManager(
                    db: $db instanceof ConnectionResolverInterface ? $db : null,
                );
            },
        );

        $this->app->singleton(
            IdempotencyStore::class,
            static function (Application $app): IdempotencyStore {
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTtl = $config instanceof ConfigRepository
                    ? $config->get('form-builder.security.idempotency_ttl_seconds', 86400)
                    : 86400;
                $ttl = is_int($rawTtl) && $rawTtl > 0
                    ? $rawTtl
                    : (is_numeric($rawTtl) && (int) $rawTtl > 0 ? (int) $rawTtl : 86400);

                $rawLock = $config instanceof ConfigRepository
                    ? $config->get('form-builder.security.idempotency_lock_seconds', 30)
                    : 30;
                $lockSeconds = is_int($rawLock) && $rawLock > 0
                    ? $rawLock
                    : (is_numeric($rawLock) && (int) $rawLock > 0 ? (int) $rawLock : 30);

                $rawWait = $config instanceof ConfigRepository
                    ? $config->get('form-builder.security.idempotency_wait_seconds', 5)
                    : 5;
                $waitSeconds = is_int($rawWait) && $rawWait >= 0
                    ? $rawWait
                    : (is_numeric($rawWait) && (int) $rawWait >= 0 ? (int) $rawWait : 5);

                $cache = $app->bound('cache.store') ? $app->make('cache.store') : null;

                return new IdempotencyStore(
                    cache: $cache instanceof CacheRepository ? $cache : null,
                    defaultTtlSeconds: $ttl,
                    lockSeconds: $lockSeconds,
                    waitSeconds: $waitSeconds,
                );
            },
        );

        $this->app->singleton(OptimisticLockGuard::class);

        $this->app->singleton(HtmlSanitizer::class);
        $this->app->singleton(ImageProcessor::class);

        $this->app->singleton(
            TempUploadLedger::class,
            static fn (Application $app): TempUploadLedger => new TempUploadLedger($app),
        );

        $this->app->singleton(
            TempUploadRepositoryContract::class,
            static fn (Application $app): TempUploadRepositoryContract => $app->make(TempUploadLedger::class),
        );

        $this->bindScopedManager(
            FileScannerManager::class,
            static fn (Application $app): FileScannerManager => new FileScannerManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getFileScanners(),
        );

        $this->app->scoped(
            ScanCoordinator::class,
            static fn (Application $app): ScanCoordinator => new ScanCoordinator(
                scanners: $app->make(FileScannerManager::class),
                ledger: $app->make(TempUploadRepositoryContract::class),
                container: $app,
            ),
        );

        $this->app->singleton(
            TempUploadStore::class,
            static fn (Application $app): TempUploadStore => new TempUploadStore($app),
        );

        $this->app->singleton(
            SubmissionIndexer::class,
            static function (Application $app): SubmissionIndexer {
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawMax = $config instanceof ConfigRepository
                    ? $config->get('form-builder.submissions.search.max_length', SubmissionIndexer::DEFAULT_MAX_SEARCH_LENGTH)
                    : SubmissionIndexer::DEFAULT_MAX_SEARCH_LENGTH;
                $maxLength = is_int($rawMax) && $rawMax > 0
                    ? $rawMax
                    : (is_numeric($rawMax) && (int) $rawMax > 0 ? (int) $rawMax : SubmissionIndexer::DEFAULT_MAX_SEARCH_LENGTH);

                return new SubmissionIndexer($maxLength);
            },
        );

        $this->app->bind(ReferenceGeneratorContract::class, static function (Application $app): ReferenceGeneratorContract {
            $config = $app->bound('config') ? $app->make('config') : null;
            $generator = $config instanceof ConfigRepository
                ? $config->get('form-builder.submissions.reference.generator', 'random')
                : 'random';

            if ($generator === null || $generator === '' || $generator === 'random') {
                return new RandomReferenceGenerator;
            }

            if (! is_string($generator) || ! class_exists($generator) || ! is_a($generator, ReferenceGeneratorContract::class, true)) {
                throw new \InvalidArgumentException(
                    "Configured form-builder.submissions.reference.generator must be 'random' or a class-string implementing ".ReferenceGeneratorContract::class.'.',
                );
            }

            $resolved = $app->make($generator);
            if (! $resolved instanceof ReferenceGeneratorContract) {
                throw new \InvalidArgumentException(
                    'Configured form-builder.submissions.reference.generator must implement '.ReferenceGeneratorContract::class.'.',
                );
            }

            return $resolved;
        });

        $this->app->singleton(
            SchemaArchive::class,
            static function (Application $app): SchemaArchive {
                $archive = new SchemaArchive($app);
                $config = $app->bound('config') ? $app->make('config') : null;

                $referenceTables = [
                    ['form-builder.submissions.table', 'form_submissions'],
                    ['form-builder.drafts.table', 'form_drafts'],
                    ['form-builder.autosave.table', 'form_autosaves'],
                    ['form-builder.revisions.table', 'form_revisions'],
                    ['form-builder.compliance.consent_table', 'form_consent_snapshots'],
                ];

                foreach ($referenceTables as [$configKey, $defaultTable]) {
                    $rawTable = $config instanceof ConfigRepository
                        ? $config->get($configKey, $defaultTable)
                        : $defaultTable;
                    $table = is_string($rawTable) && trim($rawTable) !== '' ? trim($rawTable) : $defaultTable;
                    $archive->registerReferenceTable($table);
                }

                return $archive;
            },
        );

        $this->app->singleton(
            SchemaArchiveContract::class,
            static fn (Application $app): SchemaArchiveContract => $app->make(SchemaArchive::class),
        );

        $this->app->scoped(
            SubmissionStore::class,
            static fn (Application $app): SubmissionStore => new SubmissionStore(
                indexer: $app->make(SubmissionIndexer::class),
                schemaArchive: $app->make(SchemaArchiveContract::class),
                referenceGenerator: $app->make(ReferenceGeneratorContract::class),
                container: $app,
            ),
        );

        $this->bindScopedManager(
            MediaAdapterManager::class,
            static fn (Application $app): MediaAdapterManager => new MediaAdapterManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getMediaAdapters(),
        );

        $this->app->scoped(
            MediaPromotionCoordinator::class,
            static fn (Application $app): MediaPromotionCoordinator => new MediaPromotionCoordinator(
                tempUploads: $app->make(TempUploadStore::class),
                mediaAdapters: $app->make(MediaAdapterManager::class),
            ),
        );

        $this->app->singleton(EloquentPersister::class);
        $this->app->singleton(DtoHydrator::class);
        $this->app->singleton(WebhookUrlGuard::class);

        $this->bindScopedManager(
            DestinationManager::class,
            static fn (Application $app): DestinationManager => new DestinationManager($app),
            static fn (FormBuilderRegistry $registry): array => $registry->getDestinationDrivers(),
        );

        $this->app->scoped(
            SubmissionPipeline::class,
            static fn (Application $app): SubmissionPipeline => new SubmissionPipeline($app),
        );

        $this->app->scoped(
            DeferredSubmissionStore::class,
            static function (Application $app): DeferredSubmissionStore {
                $db = $app->make('db');

                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.deferred_submissions.table', 'form_deferred_submissions')
                    : 'form_deferred_submissions';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_deferred_submissions';

                return new DeferredSubmissionStore(
                    db: $db,
                    table: $table,
                );
            },
        );

        $this->app->scoped(
            RevisionStore::class,
            static function (Application $app): RevisionStore {
                $db = $app->make('db');

                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.revisions.table', 'form_revisions')
                    : 'form_revisions';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_revisions';

                $rawMax = $config instanceof ConfigRepository
                    ? $config->get('form-builder.revisions.max_per_subject', 100)
                    : 100;
                $maxPerSubject = is_int($rawMax) && $rawMax > 0
                    ? $rawMax
                    : (is_numeric($rawMax) && (int) $rawMax > 0 ? (int) $rawMax : 100);

                return new RevisionStore(
                    db: $db,
                    table: $table,
                    defaultMaxPerSubject: $maxPerSubject,
                );
            },
        );

        $this->app->scoped(
            TemplateStore::class,
            static function (Application $app): TemplateStore {
                $db = $app->make('db');

                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.templates.table', 'form_templates')
                    : 'form_templates';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_templates';

                return new TemplateStore(
                    db: $db,
                    table: $table,
                );
            },
        );

        $this->app->scoped(
            AvailabilityGuard::class,
            static function (Application $app): AvailabilityGuard {
                $db = $app->bound('db') ? $app->make('db') : null;
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.availability.table', 'form_quota_counters')
                    : 'form_quota_counters';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_quota_counters';

                return new AvailabilityGuard(
                    db: $db instanceof ConnectionResolverInterface ? $db : null,
                    table: $table,
                );
            },
        );

        $this->app->scoped(
            ConsentSnapshotRecorder::class,
            static function (Application $app): ConsentSnapshotRecorder {
                $db = $app->bound('db') ? $app->make('db') : null;
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.compliance.consent_table', 'form_consent_snapshots')
                    : 'form_consent_snapshots';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_consent_snapshots';

                $rawSalt = $config instanceof ConfigRepository
                    ? $config->get('form-builder.compliance.ip_hash_salt')
                    : null;
                $salt = is_string($rawSalt) && trim($rawSalt) !== '' ? $rawSalt : null;

                return new ConsentSnapshotRecorder(
                    db: $db instanceof ConnectionResolverInterface ? $db : null,
                    table: $table,
                    ipHashSalt: $salt,
                );
            },
        );

        $this->app->scoped(
            DraftHandoffStore::class,
            static function (Application $app): DraftHandoffStore {
                $db = $app->bound('db') ? $app->make('db') : null;
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.drafts.handoff_table', 'form_draft_handoffs')
                    : 'form_draft_handoffs';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_draft_handoffs';

                return new DraftHandoffStore(
                    db: $db instanceof ConnectionResolverInterface ? $db : null,
                    table: $table,
                );
            },
        );

        $this->app->scoped(
            ReviewCommentStore::class,
            static function (Application $app): ReviewCommentStore {
                $db = $app->bound('db') ? $app->make('db') : null;
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.reviews.table', 'form_review_comments')
                    : 'form_review_comments';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_review_comments';

                return new ReviewCommentStore(
                    db: $db instanceof ConnectionResolverInterface ? $db : null,
                    table: $table,
                );
            },
        );

        $this->app->singleton(PresenceChannelAuthorizer::class);

        $this->app->scoped(
            PartialSubmissionStore::class,
            static function (Application $app): PartialSubmissionStore {
                $db = $app->bound('db') ? $app->make('db') : null;
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawTable = $config instanceof ConfigRepository
                    ? $config->get('form-builder.partial_capture.table', 'form_partial_submissions')
                    : 'form_partial_submissions';
                $table = is_string($rawTable) && $rawTable !== '' ? $rawTable : 'form_partial_submissions';

                return new PartialSubmissionStore(
                    db: $db instanceof ConnectionResolverInterface ? $db : null,
                    table: $table,
                );
            },
        );

        $this->app->scoped(
            McpToolRegistry::class,
            static fn (Application $app): McpToolRegistry => new McpToolRegistry(
                registry: $app->make(FormBuilderRegistry::class),
                serializer: $app->make(SchemaSerializer::class),
                container: $app,
            ),
        );

        $this->app->scoped(
            McpDraftTool::class,
            static fn (Application $app): McpDraftTool => new McpDraftTool(
                toolRegistry: $app->make(McpToolRegistry::class),
                serializer: $app->make(SchemaSerializer::class),
                exporter: $app->make(JsonSchemaExporter::class),
                cleaner: new HiddenStateCleaner,
                validator: $app->make(FormValidator::class),
                drafts: $app->make(DraftManager::class),
                tenantContext: $app->make(TenantContext::class),
                spamGuard: $app->make(SpamGuard::class),
                container: $app,
            ),
        );

        $this->app->scoped(
            McpFormServer::class,
            static function (Application $app): McpFormServer {
                $config = $app->bound('config') ? $app->make('config') : null;
                $rawName = $config instanceof ConfigRepository
                    ? $config->get('form-builder.mcp.server_name', McpFormServer::DEFAULT_SERVER_NAME)
                    : McpFormServer::DEFAULT_SERVER_NAME;
                $rawVersion = $config instanceof ConfigRepository
                    ? $config->get('form-builder.mcp.server_version', McpFormServer::DEFAULT_SERVER_VERSION)
                    : McpFormServer::DEFAULT_SERVER_VERSION;

                return new McpFormServer(
                    draftTool: $app->make(McpDraftTool::class),
                    serverName: is_string($rawName) && trim($rawName) !== '' ? trim($rawName) : McpFormServer::DEFAULT_SERVER_NAME,
                    serverVersion: is_string($rawVersion) && trim($rawVersion) !== '' ? trim($rawVersion) : McpFormServer::DEFAULT_SERVER_VERSION,
                );
            },
        );
    }

    public function boot(): void
    {
        $this->bootPlugins();
        $this->app->booted(function (): void {
            $this->bootPlugins();
            $this->app->make(PluginRegistry::class)->freeze();
        });

        $this->loadRoutesFrom(__DIR__.'/../routes/form-builder.php');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'form-builder');

        $this->registerRateLimiters();

        if ($this->app->runningInConsole()) {
            $timestamp = time();

            $this->publishes([
                __DIR__.'/../config/form-builder.php' => $this->app->configPath('form-builder.php'),
            ], 'form-builder-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations/create_form_drafts_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp).'_create_form_drafts_table.php'),
                __DIR__.'/../database/migrations/create_form_autosaves_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 1).'_create_form_autosaves_table.php'),
                __DIR__.'/../database/migrations/create_form_revisions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 2).'_create_form_revisions_table.php'),
                __DIR__.'/../database/migrations/create_form_templates_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 3).'_create_form_templates_table.php'),
                __DIR__.'/../database/migrations/create_form_deferred_submissions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 4).'_create_form_deferred_submissions_table.php'),
                __DIR__.'/../database/migrations/create_form_schema_definitions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 5).'_create_form_schema_definitions_table.php'),
                __DIR__.'/../database/migrations/create_form_telemetry_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 6).'_create_form_telemetry_table.php'),
                __DIR__.'/../database/migrations/create_form_quota_counters_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 7).'_create_form_quota_counters_table.php'),
                __DIR__.'/../database/migrations/create_form_consent_snapshots_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 8).'_create_form_consent_snapshots_table.php'),
                __DIR__.'/../database/migrations/create_form_draft_handoffs_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 9).'_create_form_draft_handoffs_table.php'),
                __DIR__.'/../database/migrations/create_form_review_comments_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 10).'_create_form_review_comments_table.php'),
                __DIR__.'/../database/migrations/create_form_partial_submissions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 11).'_create_form_partial_submissions_table.php'),
                __DIR__.'/../database/migrations/create_form_submissions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 12).'_create_form_submissions_table.php'),
                __DIR__.'/../database/migrations/create_form_schema_versions_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 13).'_create_form_schema_versions_table.php'),
                __DIR__.'/../database/migrations/create_form_temp_uploads_table.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 14).'_create_form_temp_uploads_table.php'),
                __DIR__.'/../database/migrations/add_edition_columns_to_form_base_tables.php.stub' => $this->app->databasePath('migrations/'.date('Y_m_d_His', $timestamp + 15).'_add_edition_columns_to_form_base_tables.php'),
            ], 'form-builder-migrations');

            $this->publishes([
                __DIR__.'/../lang' => $this->app->langPath('vendor/form-builder'),
            ], 'form-builder-lang');

            $this->publishes([
                __DIR__.'/../stubs' => $this->app->basePath('stubs/form-builder'),
            ], 'form-builder-stubs');

            $this->commands([
                ArchiveSchemasCommand::class,
                CheckFormsCommand::class,
                ExportSchemaCommand::class,
                GenerateTypesCommand::class,
                MakeFormCommand::class,
                MakeFormFieldCommand::class,
                MakeOptionProviderCommand::class,
                McpManifestCommand::class,
                PruneDraftsCommand::class,
                PruneSchemaVersionsCommand::class,
                PruneSubmissionsCommand::class,
                PruneTelemetryCommand::class,
                PruneUploadsCommand::class,
                PublishComponentCommand::class,
                QuarantineCommand::class,
                ScannerHealthCommand::class,
            ]);
        }
    }

    private function bootPlugins(): void
    {
        $pluginRegistry = $this->app->make(PluginRegistry::class);
        if ($pluginRegistry->isFrozen()) {
            return;
        }

        $config = $this->app->bound('config') ? $this->app->make('config') : null;
        $configuredPlugins = $config instanceof ConfigRepository
            ? $config->get('form-builder.plugins', [])
            : [];

        $registry = $this->app->make(FormBuilderRegistry::class);

        if (is_array($configuredPlugins)) {
            foreach ($configuredPlugins as $plugin) {
                if ($plugin instanceof FormPluginContract || is_string($plugin)) {
                    /** @var FormPluginContract|class-string<FormPluginContract> $plugin */
                    $pluginRegistry->register($plugin);
                }
            }
        }

        $pluginRegistry->registerAll($registry);
        $pluginRegistry->bootAll($registry);
    }

    private function registerRateLimiters(): void
    {
        $app = $this->app;
        $config = $app->bound('config') ? $app->make('config') : null;
        $configured = $config instanceof ConfigRepository
            ? $config->get('form-builder.security.rate_limits', [])
            : [];

        foreach (self::DEFAULT_RATE_LIMITS as $bucket => $defaultSpec) {
            $rawSpec = is_array($configured) && is_string($configured[$bucket] ?? null)
                ? $configured[$bucket]
                : $defaultSpec;

            [$maxAttempts, $decayMinutes] = $this->parseRateLimit($rawSpec, $defaultSpec);

            RateLimiter::for("form-builder.{$bucket}", static function (Request $request) use ($app, $maxAttempts, $decayMinutes): Limit {
                $routeFormKey = $request->route('formKey');
                $formKey = is_string($routeFormKey) && $routeFormKey !== '' ? $routeFormKey : 'global';

                $actor = $request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'anonymous';
                $actorKey = is_scalar($actor) ? (string) $actor : 'anonymous';

                $tenantKey = null;
                if ($app->bound(TenantContext::class)) {
                    try {
                        $tenantKey = $app->make(TenantContext::class)->resolveNormalized($request, enforceStrict: false);
                    } catch (InvalidTenantContextException) {
                        $tenantKey = null;
                    }
                }

                $limitKey = $tenantKey !== null
                    ? $tenantKey.'|'.$actorKey.'|'.$formKey
                    : $actorKey.'|'.$formKey;

                return Limit::perMinutes($decayMinutes, $maxAttempts)->by($limitKey);
            });
        }
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseRateLimit(string $spec, string $fallback): array
    {
        $parts = array_map('trim', explode(',', $spec));
        $max = is_numeric($parts[0]) ? max(1, (int) $parts[0]) : null;
        $decay = isset($parts[1]) && is_numeric($parts[1]) ? max(1, (int) $parts[1]) : 1;

        if ($max === null) {
            $fallbackParts = array_map('trim', explode(',', $fallback));
            $max = max(1, (int) $fallbackParts[0]);
            $decay = max(1, (int) ($fallbackParts[1] ?? 1));
        }

        return [$max, $decay];
    }

    /**
     * @template TManager of Manager
     *
     * @param  class-string<TManager>  $managerClass
     * @param  callable(Application): TManager  $factory
     * @param  callable(FormBuilderRegistry): array<string, \Closure>  $driversResolver
     */
    private function bindScopedManager(string $managerClass, callable $factory, callable $driversResolver): void
    {
        $this->app->scoped(
            $managerClass,
            static function (Application $app) use ($factory, $driversResolver): Manager {
                $manager = $factory($app);

                if ($app->bound(FormBuilderRegistry::class)) {
                    foreach ($driversResolver($app->make(FormBuilderRegistry::class)) as $name => $callback) {
                        $manager->extend($name, $callback);
                    }
                }

                return $manager;
            },
        );
    }

    /**
     * @return list<string>
     */
    private static function readStringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $items[] = trim($entry);
            }
        }

        return $items;
    }
}
