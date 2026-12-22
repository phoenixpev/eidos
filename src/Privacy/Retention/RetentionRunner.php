<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Retention;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Events\RecordsPurged;
use Eidos\Forms\Events\RetentionRunCompleted;
use Eidos\Forms\Events\RetentionRunStarted;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Privacy\Models\FormRetentionAction;
use Eidos\Forms\Privacy\Models\FormRetentionRun;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Cache\Repository as ConcreteCacheRepository;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ReflectionClass;
use ReflectionObject;
use Throwable;

final class RetentionRunner
{
    public const LOCK_KEY = 'form-builder:retention';

    public const LOCK_TTL_SECONDS = 3600;

    private const DRY_RUN_SAMPLE_LIMIT = 20;

    private readonly Container $container;

    public function __construct(
        private readonly PrivacyManager $privacy,
        private readonly LegalHoldService $legalHolds,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * Execute or preview retention across registered resources.
     *
     * Returns `null` when the concurrency lock is already held and `$throwOnLock` is `false`.
     *
     * @throws InvalidPrivacyStateException
     */
    public function run(
        bool $dryRun = false,
        ?string $onlyResource = null,
        ?string $onlyForm = null,
        int|string|null $tenantId = null,
        bool $singleTenantOnly = false,
        ?int $chunkSize = null,
        ?int $maxSeconds = null,
        string $triggeredBy = 'cli',
        ?Authenticatable $actor = null,
        bool $throwOnLock = false,
    ): ?FormRetentionRun {
        $cache = $this->container->bound(CacheFactory::class)
            ? $this->container->make(CacheFactory::class)->store()
            : null;
        $store = $cache instanceof ConcreteCacheRepository ? $cache->getStore() : null;
        $lock = $store instanceof LockProvider
            ? $store->lock(self::LOCK_KEY, self::LOCK_TTL_SECONDS)
            : null;

        if ($lock !== null && ! $lock->get()) {
            if ($throwOnLock) {
                throw InvalidPrivacyStateException::retentionRunning();
            }

            return null;
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $effectiveChunk = max(1, $chunkSize ?? $this->readIntConfig('form-builder.privacy.retention.chunk', 500));
        $effectiveMaxSeconds = max(1, $maxSeconds ?? $this->readIntConfig('form-builder.privacy.retention.max_seconds', 1800));
        $defaultAnonymiser = Anonymiser::fromString($this->readStringConfig('form-builder.privacy.retention.anonymiser', 'null'));
        $startedAt = CarbonImmutable::now();
        $deadline = microtime(true) + $effectiveMaxSeconds;

        $run = new FormRetentionRun;
        $run->tenant_id = $normalizedTenant;
        $run->dry_run = $dryRun;
        $run->status = 'running';
        $run->triggered_by = $triggeredBy;
        $run->triggered_by_type = $actor !== null ? $actor::class : null;
        $run->triggered_by_id = $actor !== null ? (string) $actor->getAuthIdentifier() : null;
        $run->started_at = $startedAt;
        $run->totals = [];
        $run->save();

        $this->dispatch(new RetentionRunStarted($run));

        /** @var array<string, array{deleted: int, anonymised: int, fields_purged: int, skipped_hold: int, file_errors: int}> $totals */
        $totals = [];
        $timedOut = false;
        $hadFileErrors = false;

        try {
            $resources = $this->privacy->retainableResources();
            if ($onlyResource !== null && trim($onlyResource) !== '') {
                $target = trim($onlyResource);
                $resources = isset($resources[$target]) ? [$target => $resources[$target]] : [];
            }

            $collected = isset($resources['form_submissions'])
                ? $this->collectFormAndFieldPolicies($onlyForm)
                : ['formPolicies' => [], 'fieldPolicies' => []];
            $formPolicies = $collected['formPolicies'];
            $fieldPolicies = $collected['fieldPolicies'];

            foreach ($resources as $resourceName => $resource) {
                if (microtime(true) >= $deadline) {
                    $timedOut = true;
                    break;
                }

                $resourceDeleted = 0;
                $resourceAnonymised = 0;
                $resourceFieldsPurged = 0;
                $resourceSkippedHold = 0;
                $resourceFileErrors = 0;

                try {
                    $policyEntries = $this->resolvePoliciesForResource($resource, $formPolicies, $onlyForm);
                    foreach ($policyEntries as $entry) {
                        if (microtime(true) >= $deadline) {
                            $timedOut = true;
                            break 2;
                        }

                        $cutoff = $entry['policy']->cutoff($startedAt);
                        if ($cutoff === null) {
                            continue;
                        }

                        $query = $resource->candidates(
                            policy: $entry['policy'],
                            cutoff: $cutoff,
                            tenantId: $singleTenantOnly ? $normalizedTenant : ($normalizedTenant ?? null),
                        );

                        if ($entry['formKey'] !== null) {
                            $query->where($query->getModel()->qualifyColumn('form_key'), $entry['formKey']);
                        } elseif ($entry['excludeFormKeys'] !== []) {
                            $query->whereNotIn($query->getModel()->qualifyColumn('form_key'), $entry['excludeFormKeys']);
                        }

                        if ($singleTenantOnly && $normalizedTenant === null) {
                            $query->whereNull($query->getModel()->qualifyColumn('tenant_id'));
                        }

                        $query->chunkById($effectiveChunk, function (Collection $records) use (
                            $run,
                            $resource,
                            $resourceName,
                            $entry,
                            $dryRun,
                            $defaultAnonymiser,
                            $deadline,
                            $normalizedTenant,
                            &$resourceDeleted,
                            &$resourceAnonymised,
                            &$resourceSkippedHold,
                            &$resourceFileErrors,
                            &$timedOut,
                            &$hadFileErrors,
                        ): bool {
                            if (microtime(true) >= $deadline) {
                                $timedOut = true;

                                return false;
                            }

                            /** @var list<string> $heldIds */
                            $heldIds = [];
                            /** @var list<Model> $eligible */
                            $eligible = [];

                            foreach ($records as $record) {
                                $holdKey = $resource->legalHoldKey($record);
                                if ($this->legalHolds->matchingHolds($holdKey, $holdKey->tenantId ?? $normalizedTenant)->isNotEmpty()) {
                                    $heldIds[] = (string) $record->getKey();

                                    continue;
                                }

                                $eligible[] = $record;
                            }

                            if ($heldIds !== []) {
                                $resourceSkippedHold += count($heldIds);
                                $this->recordAction(
                                    run: $run,
                                    tenantId: $normalizedTenant,
                                    resource: $resourceName,
                                    formKey: $entry['formKey'],
                                    action: 'skipped_hold',
                                    policySource: $entry['source'],
                                    policyKey: $entry['policy']->key(),
                                    recordIds: $dryRun ? array_slice($heldIds, 0, self::DRY_RUN_SAMPLE_LIMIT) : $heldIds,
                                    recordCount: count($heldIds),
                                    filesDeleted: 0,
                                    fileErrors: 0,
                                );
                            }

                            if ($eligible === []) {
                                return true;
                            }

                            $action = $entry['policy']->getAction();
                            if ($action === RetentionPolicy::ACTION_ANONYMISE && ! $resource->supportsAnonymise()) {
                                return true;
                            }

                            if ($dryRun) {
                                $sampleIds = array_map(
                                    static fn (Model $record): string => (string) $record->getKey(),
                                    array_slice($eligible, 0, self::DRY_RUN_SAMPLE_LIMIT),
                                );
                                $count = count($eligible);
                                if ($action === RetentionPolicy::ACTION_DELETE) {
                                    $resourceDeleted += $count;
                                } else {
                                    $resourceAnonymised += $count;
                                }

                                $this->recordAction(
                                    run: $run,
                                    tenantId: $normalizedTenant,
                                    resource: $resourceName,
                                    formKey: $entry['formKey'],
                                    action: $action,
                                    policySource: $entry['source'],
                                    policyKey: $entry['policy']->key(),
                                    recordIds: $sampleIds,
                                    recordCount: $count,
                                    filesDeleted: 0,
                                    fileErrors: 0,
                                );

                                return true;
                            }

                            $filesDeleted = 0;
                            $fileErrors = 0;
                            /** @var list<Model> $readyForDb */
                            $readyForDb = [];

                            // Files first: never delete/anonymise a row if deleting one of its files failed.
                            foreach ($eligible as $record) {
                                $recordFileFailed = false;
                                foreach ($resource->files($record) as $fileRef) {
                                    $outcome = $this->deleteStoredFile($fileRef);
                                    if ($outcome === 'deleted') {
                                        $filesDeleted++;
                                    } elseif ($outcome === 'error') {
                                        $fileErrors++;
                                        $hadFileErrors = true;
                                        $recordFileFailed = true;
                                    }
                                }

                                if (! $recordFileFailed) {
                                    $readyForDb[] = $record;
                                }
                            }

                            $resourceFileErrors += $fileErrors;

                            if ($readyForDb === []) {
                                if ($fileErrors > 0) {
                                    $this->recordAction(
                                        run: $run,
                                        tenantId: $normalizedTenant,
                                        resource: $resourceName,
                                        formKey: $entry['formKey'],
                                        action: $action,
                                        policySource: $entry['source'],
                                        policyKey: $entry['policy']->key(),
                                        recordIds: [],
                                        recordCount: 0,
                                        filesDeleted: $filesDeleted,
                                        fileErrors: $fileErrors,
                                    );
                                }

                                return true;
                            }

                            $plan = $entry['policy']->getAnonymisationPlan() ?? AnonymisationPlan::make($defaultAnonymiser);
                            $processedIds = [];

                            DB::transaction(static function () use ($readyForDb, $resource, $action, $plan, &$processedIds): void {
                                foreach ($readyForDb as $record) {
                                    $id = (string) $record->getKey();
                                    if ($action === RetentionPolicy::ACTION_DELETE) {
                                        $resource->delete($record);
                                    } else {
                                        $resource->anonymise($record, $plan);
                                    }
                                    $processedIds[] = $id;
                                }
                            });

                            $count = count($processedIds);
                            if ($action === RetentionPolicy::ACTION_DELETE) {
                                $resourceDeleted += $count;
                            } else {
                                $resourceAnonymised += $count;
                            }

                            $this->recordAction(
                                run: $run,
                                tenantId: $normalizedTenant,
                                resource: $resourceName,
                                formKey: $entry['formKey'],
                                action: $action,
                                policySource: $entry['source'],
                                policyKey: $entry['policy']->key(),
                                recordIds: $processedIds,
                                recordCount: $count,
                                filesDeleted: $filesDeleted,
                                fileErrors: $fileErrors,
                            );

                            $this->dispatch(new RecordsPurged(
                                resource: $resourceName,
                                formKey: $entry['formKey'],
                                action: $action,
                                count: $count,
                                recordIds: $processedIds,
                                tenantId: $normalizedTenant,
                            ));

                            return true;
                        });
                    }

                    if ($resourceName === 'form_submissions' && ! $timedOut && $fieldPolicies !== []) {
                        $this->applyFieldRetention(
                            run: $run,
                            resource: $resource,
                            fieldPolicies: $fieldPolicies,
                            startedAt: $startedAt,
                            deadline: $deadline,
                            effectiveChunk: $effectiveChunk,
                            dryRun: $dryRun,
                            defaultAnonymiser: $defaultAnonymiser,
                            normalizedTenant: $normalizedTenant,
                            singleTenantOnly: $singleTenantOnly,
                            resourceFieldsPurged: $resourceFieldsPurged,
                            resourceSkippedHold: $resourceSkippedHold,
                            resourceFileErrors: $resourceFileErrors,
                            timedOut: $timedOut,
                            hadFileErrors: $hadFileErrors,
                        );
                    }
                } finally {
                    $totals[$resourceName] = [
                        'deleted' => $resourceDeleted,
                        'anonymised' => $resourceAnonymised,
                        'fields_purged' => $resourceFieldsPurged,
                        'skipped_hold' => $resourceSkippedHold,
                        'file_errors' => $resourceFileErrors,
                    ];
                }
            }

            $run->totals = $totals;
            $run->status = ($timedOut || $hadFileErrors) ? 'partial' : 'completed';
            $run->finished_at = CarbonImmutable::now();
            $run->save();

            $this->dispatch(new RetentionRunCompleted($run));

            return $run;
        } catch (Throwable $exception) {
            $run->totals = $totals;
            $run->status = 'failed';
            $run->error = mb_substr(
                $exception::class.': '.(preg_replace('/[\r\n]+/', ' ', $exception->getMessage()) ?? 'error'),
                0,
                500,
            );
            $run->finished_at = CarbonImmutable::now();
            $run->save();

            $this->dispatch(new RetentionRunCompleted($run));

            throw $exception;
        } finally {
            $lock?->release();
        }
    }

    /**
     * @param  array<string, list<RetentionPolicy>>  $formPolicies
     * @return list<array{policy: RetentionPolicy, source: string, formKey: string|null, excludeFormKeys: list<string>}>
     */
    private function resolvePoliciesForResource(
        RetainableResourceContract $resource,
        array $formPolicies,
        ?string $onlyForm,
    ): array {
        $entries = [];
        $resourceName = $resource->name();

        if ($resourceName === 'form_submissions') {
            foreach ($formPolicies as $formKey => $policies) {
                $winning = $this->pickWinningPolicy($policies);
                if ($winning !== null) {
                    $entries[] = [
                        'policy' => $winning,
                        'source' => 'form',
                        'formKey' => $formKey,
                        'excludeFormKeys' => [],
                    ];
                }
            }
        }

        $configured = $this->readTablePolicy($resourceName);
        $fallback = $configured ?? $resource->defaultPolicy();
        $source = 'table';

        if ($fallback !== null && $onlyForm === null) {
            $excludedFormKeys = [];
            if ($resourceName === 'form_submissions') {
                foreach (array_keys($formPolicies) as $key) {
                    $excludedFormKeys[] = (string) $key;
                }
            }

            $entries[] = [
                'policy' => $fallback,
                'source' => $source,
                'formKey' => null,
                'excludeFormKeys' => $excludedFormKeys,
            ];
        } elseif ($fallback !== null && ! isset($formPolicies[$onlyForm])) {
            $entries[] = [
                'policy' => $fallback,
                'source' => $source,
                'formKey' => $onlyForm,
                'excludeFormKeys' => [],
            ];
        }

        return $entries;
    }

    /**
     * @param  array<string, list<array{path: string, policy: RetentionPolicy}>>  $fieldPolicies
     */
    private function applyFieldRetention(
        FormRetentionRun $run,
        RetainableResourceContract $resource,
        array $fieldPolicies,
        CarbonImmutable $startedAt,
        float $deadline,
        int $effectiveChunk,
        bool $dryRun,
        Anonymiser $defaultAnonymiser,
        ?string $normalizedTenant,
        bool $singleTenantOnly,
        int &$resourceFieldsPurged,
        int &$resourceSkippedHold,
        int &$resourceFileErrors,
        bool &$timedOut,
        bool &$hadFileErrors,
    ): void {
        $resourceName = $resource->name();

        foreach ($fieldPolicies as $formKey => $entries) {
            /** @var array<string, array{policy: RetentionPolicy, paths: list<string>}> $groups */
            $groups = [];
            foreach ($entries as $entry) {
                $policyKey = $entry['policy']->key();
                if (! isset($groups[$policyKey])) {
                    $groups[$policyKey] = [
                        'policy' => $entry['policy'],
                        'paths' => [],
                    ];
                }
                if (! in_array($entry['path'], $groups[$policyKey]['paths'], true)) {
                    $groups[$policyKey]['paths'][] = $entry['path'];
                }
            }

            foreach ($groups as $group) {
                if (microtime(true) >= $deadline) {
                    $timedOut = true;

                    return;
                }

                $cutoff = $group['policy']->cutoff($startedAt);
                if ($cutoff === null) {
                    continue;
                }

                $policyKey = $group['policy']->key();

                /** @var Builder<FormSubmission> $query */
                $query = FormSubmission::query()
                    ->withoutGlobalScope('tenant')
                    ->withTrashed()
                    ->where('form_key', $formKey);

                if ($normalizedTenant !== null) {
                    $query->where($query->getModel()->qualifyColumn('tenant_id'), $normalizedTenant);
                } elseif ($singleTenantOnly) {
                    $query->whereNull($query->getModel()->qualifyColumn('tenant_id'));
                }

                $statuses = $group['policy']->getStatuses();
                if ($statuses !== []) {
                    $query->whereIn($query->getModel()->qualifyColumn('status'), $statuses);
                }

                if ($group['policy']->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
                    $query->whereNull($query->getModel()->qualifyColumn('anonymised_at'));
                }

                $this->applySubmissionAnchorCutoff($query, $group['policy']->getAnchor(RetentionAnchor::createdAt()), $cutoff);

                $paths = $group['paths'];
                $action = $group['policy']->getAction();
                $plan = $group['policy']->getAnonymisationPlan();

                $query->chunkById($effectiveChunk, function (Collection $records) use (
                    $run,
                    $resource,
                    $resourceName,
                    $formKey,
                    $policyKey,
                    $paths,
                    $action,
                    $plan,
                    $dryRun,
                    $defaultAnonymiser,
                    $deadline,
                    $normalizedTenant,
                    &$resourceFieldsPurged,
                    &$resourceSkippedHold,
                    &$resourceFileErrors,
                    &$timedOut,
                    &$hadFileErrors,
                ): bool {
                    if (microtime(true) >= $deadline) {
                        $timedOut = true;

                        return false;
                    }

                    /** @var list<string> $heldIds */
                    $heldIds = [];
                    /** @var list<string> $heldFieldPaths */
                    $heldFieldPaths = [];
                    /** @var list<array{record: Model, paths: list<string>}> $eligible */
                    $eligible = [];

                    foreach ($records as $record) {
                        $pendingPaths = $this->pendingFieldPaths($record, $paths);
                        if ($pendingPaths === []) {
                            continue;
                        }

                        $holdKey = $resource->legalHoldKey($record);
                        if ($this->legalHolds->matchingHolds($holdKey, $holdKey->tenantId ?? $normalizedTenant)->isNotEmpty()) {
                            $heldIds[] = (string) $record->getKey();
                            $heldFieldPaths = [...$heldFieldPaths, ...$pendingPaths];

                            continue;
                        }

                        $eligible[] = ['record' => $record, 'paths' => $pendingPaths];
                    }

                    if ($heldIds !== []) {
                        $resourceSkippedHold += count($heldIds);
                        $this->recordAction(
                            run: $run,
                            tenantId: $normalizedTenant,
                            resource: $resourceName,
                            formKey: $formKey,
                            action: 'skipped_hold',
                            policySource: 'field',
                            policyKey: $policyKey,
                            recordIds: $dryRun ? array_slice($heldIds, 0, self::DRY_RUN_SAMPLE_LIMIT) : $heldIds,
                            recordCount: count($heldIds),
                            filesDeleted: 0,
                            fileErrors: 0,
                            fieldPaths: $this->uniqueSortedStrings($heldFieldPaths),
                        );
                    }

                    if ($eligible === []) {
                        return true;
                    }

                    if ($dryRun) {
                        $eligibleIds = [];
                        $eligiblePaths = [];
                        foreach ($eligible as $item) {
                            $eligibleIds[] = (string) $item['record']->getKey();
                            $eligiblePaths = [...$eligiblePaths, ...$item['paths']];
                        }

                        $count = count($eligibleIds);
                        $resourceFieldsPurged += $count;

                        $this->recordAction(
                            run: $run,
                            tenantId: $normalizedTenant,
                            resource: $resourceName,
                            formKey: $formKey,
                            action: 'purge_fields',
                            policySource: 'field',
                            policyKey: $policyKey,
                            recordIds: array_slice($eligibleIds, 0, self::DRY_RUN_SAMPLE_LIMIT),
                            recordCount: $count,
                            filesDeleted: 0,
                            fileErrors: 0,
                            fieldPaths: $this->uniqueSortedStrings($eligiblePaths),
                        );

                        return true;
                    }

                    $filesDeleted = 0;
                    $fileErrors = 0;
                    /** @var list<array{record: Model, paths: list<string>}> $readyForDb */
                    $readyForDb = [];

                    foreach ($eligible as $item) {
                        $recordFileFailed = false;
                        foreach ($resource->files($item['record']) as $fileRef) {
                            if ($fileRef->fieldPath === null || ! $this->fileMatchesAnyPath($fileRef->fieldPath, $item['paths'])) {
                                continue;
                            }

                            $outcome = $this->deleteStoredFile($fileRef);
                            if ($outcome === 'deleted') {
                                $filesDeleted++;
                            } elseif ($outcome === 'error') {
                                $fileErrors++;
                                $hadFileErrors = true;
                                $recordFileFailed = true;
                            }
                        }

                        if (! $recordFileFailed) {
                            $readyForDb[] = $item;
                        }
                    }

                    $resourceFileErrors += $fileErrors;

                    if ($readyForDb === []) {
                        if ($fileErrors > 0) {
                            $this->recordAction(
                                run: $run,
                                tenantId: $normalizedTenant,
                                resource: $resourceName,
                                formKey: $formKey,
                                action: 'purge_fields',
                                policySource: 'field',
                                policyKey: $policyKey,
                                recordIds: [],
                                recordCount: 0,
                                filesDeleted: $filesDeleted,
                                fileErrors: $fileErrors,
                                fieldPaths: $this->uniqueSortedStrings($paths),
                            );
                        }

                        return true;
                    }

                    $processedIds = [];
                    $purgedFieldPaths = [];

                    DB::transaction(static function () use ($readyForDb, $resource, $action, $plan, $defaultAnonymiser, &$processedIds, &$purgedFieldPaths): void {
                        foreach ($readyForDb as $item) {
                            $record = $item['record'];
                            $itemPaths = $item['paths'];

                            if ($action === RetentionPolicy::ACTION_DELETE) {
                                $resource->purgeFields($record, $itemPaths, Anonymiser::null());
                            } elseif ($plan !== null) {
                                foreach ($itemPaths as $fieldPath) {
                                    $resource->purgeFields($record, [$fieldPath], $plan->forField($fieldPath));
                                }
                            } else {
                                $resource->purgeFields($record, $itemPaths, $defaultAnonymiser);
                            }

                            $processedIds[] = (string) $record->getKey();
                            $purgedFieldPaths = [...$purgedFieldPaths, ...$itemPaths];
                        }
                    });

                    $count = count($processedIds);
                    $resourceFieldsPurged += $count;

                    $this->recordAction(
                        run: $run,
                        tenantId: $normalizedTenant,
                        resource: $resourceName,
                        formKey: $formKey,
                        action: 'purge_fields',
                        policySource: 'field',
                        policyKey: $policyKey,
                        recordIds: $processedIds,
                        recordCount: $count,
                        filesDeleted: $filesDeleted,
                        fileErrors: $fileErrors,
                        fieldPaths: $this->uniqueSortedStrings($purgedFieldPaths),
                    );

                    $this->dispatch(new RecordsPurged(
                        resource: $resourceName,
                        formKey: $formKey,
                        action: 'purge_fields',
                        count: $count,
                        recordIds: $processedIds,
                        tenantId: $normalizedTenant,
                    ));

                    return true;
                });
            }
        }
    }

    /**
     * @param  Builder<FormSubmission>  $query
     */
    private function applySubmissionAnchorCutoff(Builder $query, RetentionAnchor $anchor, CarbonImmutable $cutoff): void
    {
        $model = $query->getModel();

        if ($anchor->isStatusEntered()) {
            $stageCol = $model->qualifyColumn('stage_entered_at');
            $updatedCol = $model->qualifyColumn('updated_at');

            $query->where($model->qualifyColumn('status'), $anchor->status)
                ->where(static function (Builder $nested) use ($stageCol, $updatedCol, $cutoff): void {
                    $nested->where($stageCol, '<=', $cutoff)
                        ->orWhere(static function (Builder $fallback) use ($stageCol, $updatedCol, $cutoff): void {
                            $fallback->whereNull($stageCol)
                                ->where($updatedCol, '<=', $cutoff);
                        });
                });

            return;
        }

        if ($anchor->column === RetentionAnchor::SUBMITTED_AT) {
            $submittedCol = $model->qualifyColumn('submitted_at');
            $createdCol = $model->qualifyColumn('created_at');

            $query->where(static function (Builder $nested) use ($submittedCol, $createdCol, $cutoff): void {
                $nested->where($submittedCol, '<=', $cutoff)
                    ->orWhere(static function (Builder $fallback) use ($submittedCol, $createdCol, $cutoff): void {
                        $fallback->whereNull($submittedCol)
                            ->where($createdCol, '<=', $cutoff);
                    });
            });

            return;
        }

        if ($anchor->column === RetentionAnchor::LAST_ACTIVITY) {
            $editedCol = $model->qualifyColumn('last_edited_at');
            $updatedCol = $model->qualifyColumn('updated_at');

            $query->where(static function (Builder $nested) use ($editedCol, $updatedCol, $cutoff): void {
                $nested->where($editedCol, '<=', $cutoff)
                    ->orWhere(static function (Builder $fallback) use ($editedCol, $updatedCol, $cutoff): void {
                        $fallback->whereNull($editedCol)
                            ->where($updatedCol, '<=', $cutoff);
                    });
            });

            return;
        }

        $column = $anchor->column === RetentionAnchor::UPDATED_AT ? 'updated_at' : 'created_at';
        $query->where($model->qualifyColumn($column), '<=', $cutoff);
    }

    /**
     * @param  list<string>  $candidatePaths
     * @return list<string>
     */
    private function pendingFieldPaths(Model $record, array $candidatePaths): array
    {
        $rawPurged = $record->getAttribute('privacy_purged_fields');
        /** @var array<string, true> $alreadyPurged */
        $alreadyPurged = [];
        if (is_array($rawPurged)) {
            foreach ($rawPurged as $item) {
                if (is_string($item) && $item !== '') {
                    $alreadyPurged[$item] = true;
                }
            }
        }

        $rawPayload = $record->getAttribute('payload');
        /** @var array<int|string, mixed> $payload */
        $payload = is_array($rawPayload) ? $rawPayload : [];

        $rawDisplay = $record->getAttribute('display_snapshot');
        /** @var array<int|string, mixed> $displaySnapshot */
        $displaySnapshot = is_array($rawDisplay) ? $rawDisplay : [];

        $rawIndex = $record->getAttribute('index_data');
        /** @var array<int|string, mixed> $indexData */
        $indexData = is_array($rawIndex) ? $rawIndex : [];

        $pending = [];
        foreach ($candidatePaths as $path) {
            if (isset($alreadyPurged[$path])) {
                continue;
            }

            if (
                $this->pathExistsInData($payload, $path)
                || $this->pathExistsInData($displaySnapshot, $path)
                || $this->pathExistsInData($indexData, $path)
            ) {
                $pending[] = $path;
            }
        }

        return $pending;
    }

    /**
     * @param  array<int|string, mixed>  $data
     */
    private function pathExistsInData(array $data, string $path): bool
    {
        if ($data === []) {
            return false;
        }

        if (! str_contains($path, '*')) {
            return PathResolver::exists($data, $path);
        }

        return $this->wildcardPathExists($data, explode('.', $path));
    }

    /**
     * @param  array<int|string, mixed>  $current
     * @param  list<string>  $segments
     */
    private function wildcardPathExists(array $current, array $segments): bool
    {
        $segment = array_shift($segments);
        if ($segment === null) {
            return false;
        }

        if ($segment === '*') {
            foreach ($current as $value) {
                if ($segments === []) {
                    return true;
                }

                if (is_array($value) && $this->wildcardPathExists($value, $segments)) {
                    return true;
                }
            }

            return false;
        }

        $key = array_key_exists($segment, $current)
            ? $segment
            : (ctype_digit($segment) && array_key_exists((int) $segment, $current) ? (int) $segment : null);

        if ($key === null) {
            return false;
        }

        if ($segments === []) {
            return true;
        }

        return is_array($current[$key]) && $this->wildcardPathExists($current[$key], $segments);
    }

    /**
     * @param  list<string>  $patterns
     */
    private function fileMatchesAnyPath(string $candidatePath, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($candidatePath === $pattern || str_starts_with($candidatePath, $pattern.'.')) {
                return true;
            }

            if (! str_contains($pattern, '*')) {
                continue;
            }

            $candidateSegments = explode('.', $candidatePath);
            $patternSegments = explode('.', $pattern);

            if (count($candidateSegments) < count($patternSegments)) {
                continue;
            }

            $matched = true;
            foreach ($patternSegments as $index => $segment) {
                if ($segment !== '*' && $segment !== $candidateSegments[$index]) {
                    $matched = false;
                    break;
                }
            }

            if ($matched) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $items
     * @return list<string>
     */
    private function uniqueSortedStrings(array $items): array
    {
        $unique = [];
        foreach ($items as $item) {
            if ($item !== '' && ! in_array($item, $unique, true)) {
                $unique[] = $item;
            }
        }

        sort($unique, SORT_STRING);

        return $unique;
    }

    /**
     * @param  list<RetentionPolicy>  $policies
     */
    private function pickWinningPolicy(array $policies): ?RetentionPolicy
    {
        if ($policies === []) {
            return null;
        }

        $now = CarbonImmutable::now();
        usort($policies, static fn (RetentionPolicy $a, RetentionPolicy $b): int => RetentionPolicy::comparePrecedence($a, $b, $now));

        return $policies[0];
    }

    /**
     * @return array{
     *     formPolicies: array<string, list<RetentionPolicy>>,
     *     fieldPolicies: array<string, list<array{path: string, policy: RetentionPolicy}>>,
     * }
     */
    private function collectFormAndFieldPolicies(?string $onlyForm): array
    {
        if (! $this->container->bound(FormBuilderRegistry::class)) {
            return ['formPolicies' => [], 'fieldPolicies' => []];
        }

        $registry = $this->container->make(FormBuilderRegistry::class);
        $resolver = $this->container->bound(PrivacyDefaultsResolver::class)
            ? $this->container->make(PrivacyDefaultsResolver::class)
            : new PrivacyDefaultsResolver($this->container);

        $formPolicies = [];
        $fieldPolicies = [];

        foreach ($registry->all() as $formKey => $formClass) {
            if ($onlyForm !== null && $formKey !== $onlyForm) {
                continue;
            }

            if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
                continue;
            }

            if (! (new ReflectionClass($formClass))->isInstantiable()) {
                continue;
            }

            $form = $this->container->make($formClass);
            if (! $form instanceof AbstractForm) {
                continue;
            }

            $config = $form->getConfig();
            $reflection = new ReflectionObject($config);
            if ($reflection->hasMethod('getRetentionPolicies')) {
                $raw = $reflection->getMethod('getRetentionPolicies')->invoke($config);
                if (is_array($raw)) {
                    $policies = [];
                    foreach ($raw as $item) {
                        if ($item instanceof RetentionPolicy) {
                            $policies[] = $item;
                        }
                    }

                    if ($policies !== []) {
                        $formPolicies[$formKey] = $policies;
                    }
                }
            }

            /** @var array<string, mixed> $formDefaults */
            $formDefaults = [];
            if ($reflection->hasMethod('getPrivacyDefaults')) {
                $rawDefaults = $reflection->getMethod('getPrivacyDefaults')->invoke($config);
                if (is_array($rawDefaults)) {
                    /** @var array<string, mixed> $rawDefaults */
                    $formDefaults = $rawDefaults;
                }
            }

            $collectedFields = [];
            $this->collectFieldPoliciesFromNodes(
                nodes: $form->resolvedSchema(),
                resolver: $resolver,
                formDefaults: $formDefaults,
                prefix: null,
                inheritedCategories: [],
                collected: $collectedFields,
            );

            if ($collectedFields !== []) {
                $fieldPolicies[$formKey] = $collectedFields;
            }
        }

        return [
            'formPolicies' => $formPolicies,
            'fieldPolicies' => $fieldPolicies,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $formDefaults
     * @param  list<PiiCategoryContract>  $inheritedCategories
     * @param  list<array{path: string, policy: RetentionPolicy}>  $collected
     */
    private function collectFieldPoliciesFromNodes(
        array $nodes,
        PrivacyDefaultsResolver $resolver,
        array $formDefaults,
        ?string $prefix,
        array $inheritedCategories,
        array &$collected,
    ): void {
        foreach ($nodes as $node) {
            $nextInherited = $inheritedCategories;
            if ($node instanceof AbstractContainer) {
                if ($node->isNotPii()) {
                    $nextInherited = [];
                } elseif ($node->getPiiCategories() !== []) {
                    $nextInherited = $node->getPiiCategories();
                }
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                foreach ($node->getBlocks() as $block) {
                    $this->collectFieldPoliciesFromNodes(
                        nodes: $block->getSchema(),
                        resolver: $resolver,
                        formDefaults: $formDefaults,
                        prefix: "{$containerPath}.*.{$node->getDataKey()}",
                        inheritedCategories: $nextInherited,
                        collected: $collected,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $this->collectFieldPoliciesFromNodes(
                    nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                    resolver: $resolver,
                    formDefaults: $formDefaults,
                    prefix: "{$containerPath}.*",
                    inheritedCategories: $nextInherited,
                    collected: $collected,
                );

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectFieldPoliciesFromNodes(
                    nodes: $node->getChildren(),
                    resolver: $resolver,
                    formDefaults: $formDefaults,
                    prefix: $nextPrefix,
                    inheritedCategories: $nextInherited,
                    collected: $collected,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            if ($path === '') {
                continue;
            }

            $resolved = $resolver->resolve($node, $formDefaults, $inheritedCategories);
            $retention = $resolved['retention'];
            if ($retention instanceof RetentionPolicy && ! $retention->isForever()) {
                $collected[] = [
                    'path' => $path,
                    'policy' => $retention,
                ];
            }
        }
    }

    /**
     * @return 'deleted'|'missing'|'error'
     */
    private function deleteStoredFile(StoredFileRef $fileRef): string
    {
        try {
            $disk = Storage::disk($fileRef->disk);
            if (! $disk->exists($fileRef->path)) {
                return 'missing';
            }

            $deleted = $disk->delete($fileRef->path);
            if (! $deleted) {
                $verifyDisk = Storage::disk($fileRef->disk);
                if ($verifyDisk->exists($fileRef->path)) {
                    return 'error';
                }
            }

            return 'deleted';
        } catch (Throwable) {
            return 'error';
        }
    }

    /**
     * @param  list<string>  $recordIds
     * @param  list<string>|null  $fieldPaths
     */
    private function recordAction(
        FormRetentionRun $run,
        ?string $tenantId,
        string $resource,
        ?string $formKey,
        string $action,
        string $policySource,
        string $policyKey,
        array $recordIds,
        int $recordCount,
        int $filesDeleted,
        int $fileErrors,
        ?array $fieldPaths = null,
    ): void {
        $row = new FormRetentionAction;
        $row->tenant_id = $tenantId;
        $row->run_id = $run->id;
        $row->resource = $resource;
        $row->form_key = $formKey;
        $row->action = $action;
        $row->policy_source = $policySource;
        $row->policy_key = $policyKey;
        $row->field_paths = $fieldPaths;
        $row->record_count = $recordCount;
        $row->record_ids = $recordIds;
        $row->files_deleted = $filesDeleted;
        $row->file_errors = $fileErrors;
        $row->save();
    }

    private function readTablePolicy(string $resourceName): ?RetentionPolicy
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $raw = $this->container->make('config')->get("form-builder.privacy.retention.tables.{$resourceName}");
        if (! is_array($raw)) {
            return null;
        }

        /** @var array<string, mixed> $raw */
        return RetentionPolicy::fromConfigArray($raw);
    }

    private function readIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private function readStringConfig(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private function dispatch(object $event): void
    {
        if ($this->container->bound(Dispatcher::class)) {
            $this->container->make(Dispatcher::class)->dispatch($event);
        }
    }
}
