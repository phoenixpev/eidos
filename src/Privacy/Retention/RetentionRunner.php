<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Retention;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Events\RecordsPurged;
use Eidos\Forms\Events\RetentionRunCompleted;
use Eidos\Forms\Events\RetentionRunStarted;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Privacy\Models\FormRetentionAction;
use Eidos\Forms\Privacy\Models\FormRetentionRun;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\PrivacySchemaWalker;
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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use ReflectionClass;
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
        $effectiveChunk = max(1, $chunkSize ?? $this->readIntConfig('form-builder.privacy.retention.chunk', 500));
        $effectiveMaxSeconds = max(1, $maxSeconds ?? $this->readIntConfig('form-builder.privacy.retention.max_seconds', 1800));
        $lockTtl = max(self::LOCK_TTL_SECONDS, $effectiveMaxSeconds + 300);

        $cache = $this->container->bound(CacheFactory::class)
            ? $this->container->make(CacheFactory::class)->store()
            : null;
        $store = $cache instanceof ConcreteCacheRepository ? $cache->getStore() : null;
        $lock = $store instanceof LockProvider
            ? $store->lock(self::LOCK_KEY, $lockTtl)
            : null;

        if ($lock !== null && ! $lock->get()) {
            if ($throwOnLock) {
                throw InvalidPrivacyStateException::retentionRunning();
            }

            return null;
        }

        $normalizedTenant = TenantContext::normalize($tenantId);
        $normalizedOnlyForm = $onlyForm !== null && trim($onlyForm) !== '' ? trim($onlyForm) : null;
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
                ? $this->collectFormAndFieldPolicies($normalizedOnlyForm)
                : ['formPolicies' => [], 'fieldPolicies' => []];
            $formPolicies = $collected['formPolicies'];
            $fieldPolicies = $collected['fieldPolicies'];

            foreach ($resources as $resourceName => $resource) {
                if (microtime(true) >= $deadline) {
                    $timedOut = true;
                    break;
                }

                if ($normalizedOnlyForm !== null && ! $this->supportsFormScope($resource)) {
                    continue;
                }

                $resourceDeleted = 0;
                $resourceAnonymised = 0;
                $resourceFieldsPurged = 0;
                $resourceSkippedHold = 0;
                $resourceFileErrors = 0;

                try {
                    $policyEntries = $this->resolvePoliciesForResource($resource, $formPolicies, $normalizedOnlyForm);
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

                        $targetModel = $query->getModel();
                        if (! $targetModel->getConnection()->getSchemaBuilder()->hasTable($targetModel->getTable())) {
                            continue;
                        }

                        if ($entry['formKey'] !== null) {
                            $query->where($query->getModel()->qualifyColumn('form_key'), $entry['formKey']);
                        } elseif ($entry['excludeFormKeys'] !== []) {
                            $query->whereNotIn($query->getModel()->qualifyColumn('form_key'), $entry['excludeFormKeys']);
                        }

                        if ($singleTenantOnly && $normalizedTenant === null && $this->supportsTenantScope($resource)) {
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

                            /** @var array<int, LegalHoldSubjectRef> $holdKeys */
                            $holdKeys = [];
                            foreach ($records as $idx => $record) {
                                $holdKeys[$idx] = $resource->legalHoldKey($record);
                            }

                            $holdsByIdx = $this->legalHolds->matchingHoldsForChunk($holdKeys, $normalizedTenant);

                            /** @var list<string> $heldIds */
                            $heldIds = [];
                            /** @var list<Model> $eligible */
                            $eligible = [];

                            foreach ($records as $idx => $record) {
                                if (isset($holdsByIdx[$idx]) && $holdsByIdx[$idx]->isNotEmpty()) {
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

                            $plan = $entry['policy']->getAnonymisationPlan() ?? AnonymisationPlan::make($defaultAnonymiser);
                            $filesDeleted = 0;
                            $fileErrors = 0;
                            /** @var list<Model> $readyForDb */
                            $readyForDb = [];
                            $filesHandledPreTx = false;

                            if ($action === RetentionPolicy::ACTION_DELETE) {
                                $filesHandledPreTx = true;
                                // Files first: never delete a row if deleting one of its files failed.
                                // Deadline is checked before each record so a single record is never left half-deleted.
                                foreach ($eligible as $record) {
                                    if (microtime(true) >= $deadline) {
                                        $timedOut = true;
                                        break;
                                    }

                                    $recordFileFailed = false;
                                    foreach ($resource->files($record) as $fileRef) {
                                        $outcome = $this->deleteStoredFile($fileRef, $resourceName);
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
                            } elseif (method_exists($resource, 'filesForAnonymise')) {
                                $filesHandledPreTx = true;
                                // Delete only targeted PII files for anonymisation; never bulk-delete notPii() uploads.
                                foreach ($eligible as $record) {
                                    if (microtime(true) >= $deadline) {
                                        $timedOut = true;
                                        break;
                                    }

                                    $recordFileFailed = false;
                                    $targetedFiles = $resource->filesForAnonymise($record, $plan);
                                    if (is_iterable($targetedFiles)) {
                                        foreach ($targetedFiles as $fileRef) {
                                            if (! $fileRef instanceof StoredFileRef) {
                                                continue;
                                            }

                                            $outcome = $this->deleteStoredFile($fileRef, $resourceName);
                                            if ($outcome === 'deleted') {
                                                $filesDeleted++;
                                            } elseif ($outcome === 'error') {
                                                $fileErrors++;
                                                $hadFileErrors = true;
                                                $recordFileFailed = true;
                                            }
                                        }
                                    }

                                    if (! $recordFileFailed) {
                                        $readyForDb[] = $record;
                                    }
                                }
                            } else {
                                // Resource does not expose targeted anonymise files; delegate targeted
                                // PII file deletion to anonymise() so notPii() uploads stay intact.
                                $readyForDb = $eligible;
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

                                return ! $timedOut;
                            }

                            $processedIds = [];

                            DB::transaction(static function () use ($readyForDb, $resource, $action, $plan, $filesHandledPreTx, &$processedIds): void {
                                foreach ($readyForDb as $record) {
                                    $id = (string) $record->getKey();
                                    if ($action === RetentionPolicy::ACTION_DELETE) {
                                        if (method_exists($resource, 'deleteWithoutFiles')) {
                                            $resource->deleteWithoutFiles($record);
                                        } else {
                                            $resource->delete($record);
                                        }
                                    } elseif ($filesHandledPreTx && method_exists($resource, 'anonymiseWithoutFiles')) {
                                        $resource->anonymiseWithoutFiles($record, $plan);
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

                            return ! $timedOut;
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
            $run->error = mb_substr($exception::class, 0, 500);
            $run->finished_at = CarbonImmutable::now();
            $run->save();

            $this->logError('Retention run failed.', [
                'run_id' => $run->id,
                'tenant_id' => $normalizedTenant,
                'dry_run' => $dryRun,
                'exception' => $exception::class,
            ]);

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
        } elseif ($fallback !== null && ($resourceName !== 'form_submissions' || ! isset($formPolicies[$onlyForm]))) {
            $entries[] = [
                'policy' => $fallback,
                'source' => $source,
                'formKey' => $onlyForm,
                'excludeFormKeys' => [],
            ];
        }

        return $entries;
    }

    private function supportsFormScope(RetainableResourceContract $resource): bool
    {
        if (method_exists($resource, 'supportsFormScope')) {
            return (bool) $resource->supportsFormScope();
        }

        return false;
    }

    private function supportsTenantScope(RetainableResourceContract $resource): bool
    {
        if (method_exists($resource, 'supportsTenantScope')) {
            return (bool) $resource->supportsTenantScope();
        }

        return true;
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
            if (microtime(true) >= $deadline) {
                $timedOut = true;

                return;
            }

            /** @var array<string, RetentionPolicy> $winningByPath */
            $winningByPath = [];
            foreach ($entries as $entry) {
                $path = $entry['path'];
                if (
                    ! isset($winningByPath[$path])
                    || RetentionPolicy::comparePrecedence($entry['policy'], $winningByPath[$path], $startedAt) < 0
                ) {
                    $winningByPath[$path] = $entry['policy'];
                }
            }

            /** @var array<string, array{policyKey: string, policy: RetentionPolicy, cutoff: CarbonImmutable, paths: list<string>}> $groups */
            $groups = [];
            foreach ($winningByPath as $path => $policy) {
                $cutoff = $policy->cutoff($startedAt);
                if ($cutoff === null) {
                    continue;
                }

                $policyKey = $policy->key();
                if (! isset($groups[$policyKey])) {
                    $groups[$policyKey] = [
                        'policyKey' => $policyKey,
                        'policy' => $policy,
                        'cutoff' => $cutoff,
                        'paths' => [],
                    ];
                }

                $groups[$policyKey]['paths'][] = $path;
            }

            if ($groups === []) {
                continue;
            }

            $groupList = array_values($groups);

            /** @var Builder<FormSubmission> $query */
            $query = FormSubmission::query()
                ->withoutGlobalScope('tenant')
                ->withTrashed()
                ->where('form_key', $formKey);

            if ($normalizedTenant !== null) {
                $query->where($query->getModel()->qualifyColumn('tenant_id'), $normalizedTenant);
            } elseif ($singleTenantOnly && $this->supportsTenantScope($resource)) {
                $query->whereNull($query->getModel()->qualifyColumn('tenant_id'));
            }

            $query->where(function (Builder $anyGroup) use ($groupList): void {
                foreach ($groupList as $group) {
                    $anyGroup->orWhere(function (Builder $groupScope) use ($group): void {
                        $statuses = $group['policy']->getStatuses();
                        if ($statuses !== []) {
                            $groupScope->whereIn($groupScope->getModel()->qualifyColumn('status'), $statuses);
                        }

                        if ($group['policy']->getAction() === RetentionPolicy::ACTION_ANONYMISE) {
                            $groupScope->whereNull($groupScope->getModel()->qualifyColumn('anonymised_at'));
                        }

                        $this->applySubmissionAnchorCutoff(
                            $groupScope,
                            $group['policy']->getAnchor(RetentionAnchor::createdAt()),
                            $group['cutoff'],
                        );

                        $targetPaths = $group['paths'];
                        if ($targetPaths !== [] && count($targetPaths) <= 20) {
                            $purgedCol = $groupScope->getModel()->qualifyColumn('privacy_purged_fields');
                            $groupScope->where(static function (Builder $unpurged) use ($purgedCol, $targetPaths): void {
                                $unpurged->whereNull($purgedCol);
                                foreach ($targetPaths as $targetPath) {
                                    $unpurged->orWhereJsonDoesntContain($purgedCol, $targetPath);
                                }
                            });
                        }
                    });
                }
            });

            $query->chunkById($effectiveChunk, function (Collection $records) use (
                $run,
                $resource,
                $resourceName,
                $formKey,
                $groupList,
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

                /** @var array<int, array{record: Model, groups: list<array{policyKey: string, policy: RetentionPolicy, paths: list<string>}>, paths: list<string>}> $candidates */
                $candidates = [];
                /** @var array<int, LegalHoldSubjectRef> $holdKeys */
                $holdKeys = [];

                foreach ($records as $idx => $record) {
                    $matchingGroups = [];
                    $allPaths = [];

                    foreach ($groupList as $group) {
                        if (! $this->recordMatchesFieldPolicy($record, $group['policy'], $group['cutoff'])) {
                            continue;
                        }

                        $pendingPaths = $this->pendingFieldPaths($record, $group['paths']);
                        if ($pendingPaths === []) {
                            continue;
                        }

                        $matchingGroups[] = [
                            'policyKey' => $group['policyKey'],
                            'policy' => $group['policy'],
                            'paths' => $pendingPaths,
                        ];
                        $allPaths = [...$allPaths, ...$pendingPaths];
                    }

                    if ($matchingGroups === []) {
                        continue;
                    }

                    $candidates[$idx] = [
                        'record' => $record,
                        'groups' => $matchingGroups,
                        'paths' => $this->uniqueSortedStrings($allPaths),
                    ];
                    $holdKeys[$idx] = $resource->legalHoldKey($record);
                }

                if ($candidates === []) {
                    return true;
                }

                $holdsByIdx = $this->legalHolds->matchingHoldsForChunk($holdKeys, $normalizedTenant);

                /** @var array<string, array{ids: list<string>, paths: list<string>}> $heldByPolicy */
                $heldByPolicy = [];
                $heldRecordCount = 0;
                /** @var list<array{record: Model, groups: list<array{policyKey: string, policy: RetentionPolicy, paths: list<string>}>, paths: list<string>}> $eligible */
                $eligible = [];

                foreach ($candidates as $idx => $candidate) {
                    if (isset($holdsByIdx[$idx]) && $holdsByIdx[$idx]->isNotEmpty()) {
                        $heldRecordCount++;
                        $recordId = (string) $candidate['record']->getKey();
                        foreach ($candidate['groups'] as $groupMatch) {
                            $policyKey = $groupMatch['policyKey'];
                            if (! isset($heldByPolicy[$policyKey])) {
                                $heldByPolicy[$policyKey] = ['ids' => [], 'paths' => []];
                            }
                            $heldByPolicy[$policyKey]['ids'][] = $recordId;
                            $heldByPolicy[$policyKey]['paths'] = [...$heldByPolicy[$policyKey]['paths'], ...$groupMatch['paths']];
                        }

                        continue;
                    }

                    $eligible[] = $candidate;
                }

                if ($heldRecordCount > 0) {
                    $resourceSkippedHold += $heldRecordCount;
                    foreach ($heldByPolicy as $policyKey => $heldData) {
                        $this->recordAction(
                            run: $run,
                            tenantId: $normalizedTenant,
                            resource: $resourceName,
                            formKey: $formKey,
                            action: 'skipped_hold',
                            policySource: 'field',
                            policyKey: $policyKey,
                            recordIds: $dryRun ? array_slice($heldData['ids'], 0, self::DRY_RUN_SAMPLE_LIMIT) : $heldData['ids'],
                            recordCount: count($heldData['ids']),
                            filesDeleted: 0,
                            fileErrors: 0,
                            fieldPaths: $this->uniqueSortedStrings($heldData['paths']),
                        );
                    }
                }

                if ($eligible === []) {
                    return true;
                }

                if ($dryRun) {
                    /** @var array<string, array{ids: list<string>, paths: list<string>}> $dryByPolicy */
                    $dryByPolicy = [];
                    foreach ($eligible as $item) {
                        $recordId = (string) $item['record']->getKey();
                        foreach ($item['groups'] as $groupMatch) {
                            $policyKey = $groupMatch['policyKey'];
                            if (! isset($dryByPolicy[$policyKey])) {
                                $dryByPolicy[$policyKey] = ['ids' => [], 'paths' => []];
                            }
                            $dryByPolicy[$policyKey]['ids'][] = $recordId;
                            $dryByPolicy[$policyKey]['paths'] = [...$dryByPolicy[$policyKey]['paths'], ...$groupMatch['paths']];
                        }
                    }

                    $resourceFieldsPurged += count($eligible);
                    foreach ($dryByPolicy as $policyKey => $dryData) {
                        $this->recordAction(
                            run: $run,
                            tenantId: $normalizedTenant,
                            resource: $resourceName,
                            formKey: $formKey,
                            action: 'purge_fields',
                            policySource: 'field',
                            policyKey: $policyKey,
                            recordIds: array_slice($dryData['ids'], 0, self::DRY_RUN_SAMPLE_LIMIT),
                            recordCount: count($dryData['ids']),
                            filesDeleted: 0,
                            fileErrors: 0,
                            fieldPaths: $this->uniqueSortedStrings($dryData['paths']),
                        );
                    }

                    return true;
                }

                /** @var array<string, array{ids: list<string>, paths: list<string>, filesDeleted: int, fileErrors: int}> $policyStats */
                $policyStats = [];
                $chunkFileErrors = 0;
                /** @var list<array{record: Model, groups: list<array{policyKey: string, policy: RetentionPolicy, paths: list<string>}>, paths: list<string>}> $readyForDb */
                $readyForDb = [];

                // Deadline is checked before each record so a single record is never left half-deleted.
                foreach ($eligible as $item) {
                    if (microtime(true) >= $deadline) {
                        $timedOut = true;
                        break;
                    }

                    foreach ($item['groups'] as $groupMatch) {
                        $policyKey = $groupMatch['policyKey'];
                        if (! isset($policyStats[$policyKey])) {
                            $policyStats[$policyKey] = [
                                'ids' => [],
                                'paths' => [],
                                'filesDeleted' => 0,
                                'fileErrors' => 0,
                            ];
                        }
                        $policyStats[$policyKey]['paths'] = [...$policyStats[$policyKey]['paths'], ...$groupMatch['paths']];
                    }

                    $recordFileFailed = false;
                    foreach ($resource->files($item['record']) as $fileRef) {
                        if ($fileRef->fieldPath === null || ! $this->fileMatchesAnyPath($fileRef->fieldPath, $item['paths'])) {
                            continue;
                        }

                        $owningPolicyKey = $item['groups'][0]['policyKey'];
                        foreach ($item['groups'] as $groupMatch) {
                            if ($this->fileMatchesAnyPath($fileRef->fieldPath, $groupMatch['paths'])) {
                                $owningPolicyKey = $groupMatch['policyKey'];
                                break;
                            }
                        }

                        $outcome = $this->deleteStoredFile($fileRef, $resourceName);
                        $policyStats[$owningPolicyKey] ??= [
                            'ids' => [],
                            'paths' => [],
                            'filesDeleted' => 0,
                            'fileErrors' => 0,
                        ];
                        if ($outcome === 'deleted') {
                            $policyStats[$owningPolicyKey]['filesDeleted']++;
                        } elseif ($outcome === 'error') {
                            $policyStats[$owningPolicyKey]['fileErrors']++;
                            $chunkFileErrors++;
                            $hadFileErrors = true;
                            $recordFileFailed = true;
                        }
                    }

                    if (! $recordFileFailed) {
                        $readyForDb[] = $item;
                    }
                }

                $resourceFileErrors += $chunkFileErrors;

                if ($readyForDb === []) {
                    if ($chunkFileErrors > 0) {
                        foreach ($policyStats as $policyKey => $stats) {
                            if ($stats['filesDeleted'] === 0 && $stats['fileErrors'] === 0) {
                                continue;
                            }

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
                                filesDeleted: $stats['filesDeleted'],
                                fileErrors: $stats['fileErrors'],
                                fieldPaths: $this->uniqueSortedStrings($stats['paths']),
                            );
                        }
                    }

                    return ! $timedOut;
                }

                DB::transaction(static function () use ($readyForDb, $resource, $defaultAnonymiser, &$policyStats): void {
                    foreach ($readyForDb as $item) {
                        $record = $item['record'];
                        $itemPaths = $item['paths'];
                        $matchingGroups = $item['groups'];

                        $singleAnonymiser = null;
                        if (count($matchingGroups) === 1) {
                            $onlyPolicy = $matchingGroups[0]['policy'];
                            $onlyPlan = $onlyPolicy->getAnonymisationPlan();
                            if ($onlyPolicy->getAction() === RetentionPolicy::ACTION_DELETE) {
                                $singleAnonymiser = Anonymiser::null();
                            } elseif ($onlyPlan === null) {
                                $singleAnonymiser = $defaultAnonymiser;
                            } elseif ($onlyPlan->isEmpty()) {
                                $singleAnonymiser = $onlyPlan->defaultAnonymiser();
                            }
                        }

                        if ($singleAnonymiser !== null) {
                            if (method_exists($resource, 'purgeFieldsWithoutFiles')) {
                                $resource->purgeFieldsWithoutFiles($record, $itemPaths, $singleAnonymiser);
                            } else {
                                $resource->purgeFields($record, $itemPaths, $singleAnonymiser);
                            }
                        } else {
                            $combinedPlan = AnonymisationPlan::make($defaultAnonymiser);
                            foreach ($matchingGroups as $groupMatch) {
                                $groupPolicy = $groupMatch['policy'];
                                $groupPlan = $groupPolicy->getAnonymisationPlan();
                                foreach ($groupMatch['paths'] as $fieldPath) {
                                    $anonymiser = match (true) {
                                        $groupPolicy->getAction() === RetentionPolicy::ACTION_DELETE => Anonymiser::null(),
                                        $groupPlan !== null => $groupPlan->forField($fieldPath),
                                        default => $defaultAnonymiser,
                                    };
                                    $combinedPlan->field($fieldPath, $anonymiser, $groupPlan?->categoryForField($fieldPath));
                                }
                            }

                            if (method_exists($resource, 'purgeFieldsWithPlan')) {
                                $resource->purgeFieldsWithPlan($record, $itemPaths, $combinedPlan, false);
                            } else {
                                foreach ($itemPaths as $fieldPath) {
                                    $fieldAnonymiser = $combinedPlan->forField($fieldPath);
                                    if (method_exists($resource, 'purgeFieldsWithoutFiles')) {
                                        $resource->purgeFieldsWithoutFiles($record, [$fieldPath], $fieldAnonymiser);
                                    } else {
                                        $resource->purgeFields($record, [$fieldPath], $fieldAnonymiser);
                                    }
                                }
                            }
                        }

                        $recordId = (string) $record->getKey();
                        foreach ($matchingGroups as $groupMatch) {
                            $policyStats[$groupMatch['policyKey']] ??= [
                                'ids' => [],
                                'paths' => [],
                                'filesDeleted' => 0,
                                'fileErrors' => 0,
                            ];
                            $policyStats[$groupMatch['policyKey']]['ids'][] = $recordId;
                        }
                    }
                });

                $resourceFieldsPurged += count($readyForDb);

                foreach ($policyStats as $policyKey => $stats) {
                    $processedIds = $stats['ids'];
                    $count = count($processedIds);
                    if ($count === 0 && $stats['fileErrors'] === 0) {
                        continue;
                    }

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
                        filesDeleted: $stats['filesDeleted'],
                        fileErrors: $stats['fileErrors'],
                        fieldPaths: $this->uniqueSortedStrings($stats['paths']),
                    );

                    if ($count > 0) {
                        $this->dispatch(new RecordsPurged(
                            resource: $resourceName,
                            formKey: $formKey,
                            action: 'purge_fields',
                            count: $count,
                            recordIds: $processedIds,
                            tenantId: $normalizedTenant,
                        ));
                    }
                }

                return ! $timedOut;
            });
        }
    }

    private function recordMatchesFieldPolicy(Model $record, RetentionPolicy $policy, CarbonImmutable $cutoff): bool
    {
        $statuses = $policy->getStatuses();
        if ($statuses !== []) {
            $rawStatus = $record->getAttribute('status');
            $status = is_string($rawStatus) ? $rawStatus : null;
            if ($status === null || ! in_array($status, $statuses, true)) {
                return false;
            }
        }

        if ($policy->getAction() === RetentionPolicy::ACTION_ANONYMISE && $record->getAttribute('anonymised_at') !== null) {
            return false;
        }

        $anchor = $policy->getAnchor(RetentionAnchor::createdAt());

        if ($anchor->isStatusEntered()) {
            $rawStatus = $record->getAttribute('status');
            if ($rawStatus !== $anchor->status) {
                return false;
            }

            $timestamp = $this->toImmutableDate($record->getAttribute('stage_entered_at'))
                ?? $this->toImmutableDate($record->getAttribute('updated_at'));
        } elseif ($anchor->column === RetentionAnchor::SUBMITTED_AT) {
            $timestamp = $this->toImmutableDate($record->getAttribute('submitted_at'))
                ?? $this->toImmutableDate($record->getAttribute('created_at'));
        } elseif ($anchor->column === RetentionAnchor::LAST_ACTIVITY) {
            $timestamp = $this->toImmutableDate($record->getAttribute('last_edited_at'))
                ?? $this->toImmutableDate($record->getAttribute('updated_at'));
        } elseif ($anchor->column === RetentionAnchor::UPDATED_AT) {
            $timestamp = $this->toImmutableDate($record->getAttribute('updated_at'));
        } else {
            $timestamp = $this->toImmutableDate($record->getAttribute('created_at'));
        }

        return $timestamp !== null && $timestamp->lessThanOrEqualTo($cutoff);
    }

    private function toImmutableDate(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof CarbonImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        if (is_string($value) && trim($value) !== '') {
            try {
                return CarbonImmutable::parse($value);
            } catch (Throwable) {
                return null;
            }
        }

        return null;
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
            $policies = $config->getRetentionPolicies();
            if ($policies !== []) {
                $formPolicies[$formKey] = $policies;
            }

            $formDefaults = $config->getPrivacyDefaults();
            $collectedFields = [];
            foreach (PrivacySchemaWalker::walk($form->resolvedSchema(), $resolver, $formDefaults) as $walked) {
                if ($walked['path'] === '') {
                    continue;
                }

                $retention = $walked['resolved']['retention'];
                if ($retention instanceof RetentionPolicy && ! $retention->isForever()) {
                    $collectedFields[] = [
                        'path' => $walked['path'],
                        'policy' => $retention,
                    ];
                }
            }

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
     * @return 'deleted'|'missing'|'error'
     */
    private function deleteStoredFile(StoredFileRef $fileRef, string $resourceName): string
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
                    $this->logWarning('Failed to delete stored file during retention.', [
                        'resource' => $resourceName,
                        'disk' => $fileRef->disk,
                        'exception' => 'delete_returned_false',
                    ]);

                    return 'error';
                }
            }

            return 'deleted';
        } catch (Throwable $exception) {
            $this->logWarning('Failed to delete stored file during retention.', [
                'resource' => $resourceName,
                'disk' => $fileRef->disk,
                'exception' => $exception::class,
            ]);

            return 'error';
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        try {
            if ($this->container->bound('log')) {
                Log::warning($message, $context);
            }
        } catch (Throwable) {
            // Logging failures must not interfere with retention safety guarantees.
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logError(string $message, array $context): void
    {
        try {
            if ($this->container->bound('log')) {
                Log::error($message, $context);
            }
        } catch (Throwable) {
            // Logging failures must not mask the original retention exception.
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
