<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Retention;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Events\RecordsPurged;
use Eidos\Forms\Events\RetentionRunCompleted;
use Eidos\Forms\Events\RetentionRunStarted;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Privacy\Models\FormRetentionAction;
use Eidos\Forms\Privacy\Models\FormRetentionRun;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Cache\Repository as ConcreteCacheRepository;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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

            $formPolicies = $this->collectFormPolicies($onlyForm);

            foreach ($resources as $resourceName => $resource) {
                if (microtime(true) >= $deadline) {
                    $timedOut = true;
                    break;
                }

                $resourceDeleted = 0;
                $resourceAnonymised = 0;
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
                } finally {
                    $totals[$resourceName] = [
                        'deleted' => $resourceDeleted,
                        'anonymised' => $resourceAnonymised,
                        'fields_purged' => 0,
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
     * @return list<array{policy: RetentionPolicy, source: string, formKey: string|null}>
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
                    ];
                }
            }
        }

        $configured = $this->readTablePolicy($resourceName);
        $fallback = $configured ?? $resource->defaultPolicy();
        $source = 'table';

        if ($fallback !== null && $onlyForm === null) {
            $entries[] = [
                'policy' => $fallback,
                'source' => $source,
                'formKey' => null,
            ];
        } elseif ($fallback !== null && ! isset($formPolicies[$onlyForm])) {
            $entries[] = [
                'policy' => $fallback,
                'source' => $source,
                'formKey' => $onlyForm,
            ];
        }

        return $entries;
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
     * @return array<string, list<RetentionPolicy>>
     */
    private function collectFormPolicies(?string $onlyForm): array
    {
        if (! $this->container->bound(FormBuilderRegistry::class)) {
            return [];
        }

        $registry = $this->container->make(FormBuilderRegistry::class);
        $result = [];

        foreach ($registry->all() as $formKey => $formClass) {
            if ($onlyForm !== null && $formKey !== $onlyForm) {
                continue;
            }

            if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
                continue;
            }

            $form = $this->container->make($formClass);
            if (! $form instanceof AbstractForm) {
                continue;
            }

            $config = $form->getConfig();
            $reflection = new ReflectionObject($config);
            if (! $reflection->hasMethod('getRetentionPolicies')) {
                continue;
            }

            $raw = $reflection->getMethod('getRetentionPolicies')->invoke($config);
            if (! is_array($raw)) {
                continue;
            }

            $policies = [];
            foreach ($raw as $item) {
                if ($item instanceof RetentionPolicy) {
                    $policies[] = $item;
                }
            }

            if ($policies !== []) {
                $result[$formKey] = $policies;
            }
        }

        return $result;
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
    ): void {
        $row = new FormRetentionAction;
        $row->tenant_id = $tenantId;
        $row->run_id = $run->id;
        $row->resource = $resource;
        $row->form_key = $formKey;
        $row->action = $action;
        $row->policy_source = $policySource;
        $row->policy_key = $policyKey;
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
