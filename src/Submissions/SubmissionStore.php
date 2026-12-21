<?php

declare(strict_types=1);

namespace Eidos\Forms\Submissions;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\ReferenceGeneratorContract;
use Eidos\Forms\Contracts\SchemaArchiveContract;
use Eidos\Forms\Events\SubmissionDeleted;
use Eidos\Forms\Events\SubmissionProcessed;
use Eidos\Forms\Events\SubmissionProcessingFailed;
use Eidos\Forms\Events\SubmissionReceived;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\ReferenceCollisionException;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\Config\SubmissionConfig;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Schema\History\SchemaArchive;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Octane-safe, request-scoped submission persistence service.
 * Bind as `scoped()` in the service container — holds zero static mutable state.
 */
final class SubmissionStore
{
    private const DEFAULT_PREFIX = 'FB';

    private const DEFAULT_MAX_ATTEMPTS = 5;

    private const MAX_USER_AGENT_LENGTH = 512;

    private ?FormSubmission $lastRecorded = null;

    /** @var array<string, FormSubmission> */
    private array $lastRecordedByForm = [];

    public function __construct(
        private readonly ?SubmissionIndexer $indexer = null,
        private readonly ?SchemaArchiveContract $schemaArchive = null,
        private readonly ?ReferenceGeneratorContract $referenceGenerator = null,
        private readonly ?Container $container = null,
    ) {}

    /**
     * Persist a submission row with reference-collision retry, encrypted payload, HKDF hashes, and inbox projections.
     *
     * @param  array<string, mixed>  $values  Validated, sanitized values (toFrontend shape).
     * @param  array<string, mixed>  $meta  Non-PII metadata overrides (raw IP keys are stripped).
     * @param  array<string, array<string, string>>|null  $displaySnapshot  Optional pre-resolved option labels.
     * @param  list<NodeContract>|null  $nodes  Optional pre-resolved schema nodes.
     *
     * @throws ReferenceCollisionException
     */
    public function record(
        AbstractForm $form,
        array $values,
        string $processingStatus = 'processing',
        ?string $status = null,
        ?Request $request = null,
        ?Authenticatable $submitter = null,
        ?Model $subject = null,
        ?string $idempotencyKey = null,
        array $meta = [],
        ?array $displaySnapshot = null,
        bool $transient = false,
        ?DateTimeInterface $releaseAt = null,
        ?string $locale = null,
        ?string $schemaHash = null,
        ?array $nodes = null,
        int|string|null $tenantId = null,
        ?SubmissionConfig $submissionConfig = null,
        bool $dispatchEvent = true,
    ): FormSubmission {
        $container = $this->container ?? IlluminateContainer::getInstance();
        $resolvedNodes = $nodes ?? $form->resolvedSchema();
        $resolvedTenantId = $tenantId !== null
            ? TenantContext::normalize($tenantId)
            : $this->resolveTenantId($container, $request);
        $resolvedConfig = $submissionConfig ?? $this->resolveSubmissionConfig($form);

        $resolvedSchemaHash = ($schemaHash !== null && $schemaHash !== '')
            ? strtolower(trim($schemaHash))
            : $this->resolveSchemaArchive($container)->ensure($form);

        $filteredValues = $values;
        $this->pruneExcludedValues($resolvedNodes, $values, $filteredValues, null);

        $storePayload = $resolvedConfig === null || $resolvedConfig->storePayload;
        $storedPayload = $storePayload ? $filteredValues : null;

        $indexResult = $this->resolveIndexer($container)->buildIndex($resolvedNodes, $filteredValues);
        $resolvedDisplaySnapshot = $displaySnapshot ?? $this->buildDisplaySnapshot($resolvedNodes, $filteredValues);
        if ($resolvedDisplaySnapshot === []) {
            $resolvedDisplaySnapshot = null;
        }

        $guestEmail = null;
        $guestEmailHash = null;
        if ($submitter === null) {
            $guestEmail = $this->extractGuestEmail($resolvedNodes, $filteredValues, $resolvedConfig?->guestEmailField);
            if ($guestEmail !== null) {
                $blindIndexKey = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);
                $guestEmailHash = hash_hmac('sha256', 'type:guest_email:'.Str::lower($guestEmail), $blindIndexKey);
            }
        }

        [$submitterType, $submitterId] = $this->extractSubmitterMorph($submitter);
        $resolvedSubject = $subject ?? $form->getRecord();
        $subjectType = $resolvedSubject?->getMorphClass();
        $rawSubjectKey = $resolvedSubject?->getKey();
        $subjectId = is_int($rawSubjectKey) || is_string($rawSubjectKey) ? (string) $rawSubjectKey : null;

        $resolvedMeta = $this->buildMeta($meta, $request);
        $normalizedIdempotencyKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? trim($idempotencyKey)
            : null;
        $now = CarbonImmutable::now('UTC');
        $resolvedReleaseAt = $releaseAt !== null ? CarbonImmutable::instance($releaseAt)->setTimezone('UTC') : null;
        $resolvedLocale = ($locale !== null && trim($locale) !== '') ? trim($locale) : $this->resolveLocale($container);

        $prefix = $resolvedConfig !== null
            ? $resolvedConfig->resolvedPrefix($this->defaultPrefix($container))
            : $this->defaultPrefix($container);
        $maxAttempts = $this->maxAttempts($container);
        $generator = $this->resolveReferenceGenerator($container);

        $attributes = [
            'tenant_id' => $resolvedTenantId,
            'form_key' => $form->id(),
            'form_class' => $form::class,
            'form_version' => $form->version(),
            'schema_hash' => $resolvedSchemaHash,
            'status' => ($status !== null && trim($status) !== '') ? trim($status) : 'submitted',
            'processing_status' => trim($processingStatus) !== '' ? trim($processingStatus) : 'processing',
            'workflow_round' => 1,
            'submitter_type' => $submitterType,
            'submitter_id' => $submitterId,
            'guest_email' => $guestEmail,
            'guest_email_hash' => $guestEmailHash,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'payload' => $storedPayload,
            'display_snapshot' => $resolvedDisplaySnapshot,
            'index_data' => $indexResult['index_data'],
            'search_text' => $indexResult['search_text'],
            'locale' => $resolvedLocale,
            'idempotency_key' => $normalizedIdempotencyKey,
            'meta' => $resolvedMeta,
            'release_at' => $resolvedReleaseAt,
            'submitted_at' => $now,
            'edit_token_version' => 1,
            'edit_count' => 0,
            'lock_version' => 0,
            'transient' => $transient,
        ];

        $submission = $this->insertWithReferenceRetry(
            formKey: $form->id(),
            tenantId: $resolvedTenantId,
            prefix: $prefix,
            maxAttempts: $maxAttempts,
            generator: $generator,
            attributes: $attributes,
        );

        $this->rememberRecorded($submission);

        if ($dispatchEvent) {
            $this->dispatch($container, new SubmissionReceived($submission));
        }

        return $submission;
    }

    /**
     * Mark a submission as completed.
     *
     * Callers passing `$payload` should also pass `$form` so excluded/sensitive fields
     * are re-pruned and `storePayload = false` is respected.
     *
     * @param  array<string, mixed>|null  $payload
     * @param  list<NodeContract>|null  $nodes  Optional pre-resolved schema nodes.
     */
    public function markCompleted(
        FormSubmission $submission,
        bool $dispatchEvent = true,
        ?Model $subject = null,
        ?array $payload = null,
        ?AbstractForm $form = null,
        ?array $nodes = null,
    ): FormSubmission {
        $submission->processing_status = 'completed';
        $submission->processed_at = CarbonImmutable::now('UTC');

        if ($subject !== null) {
            $submission->subject_type = $subject->getMorphClass();
            $rawSubjectKey = $subject->getKey();
            $submission->subject_id = is_int($rawSubjectKey) || is_string($rawSubjectKey) ? (string) $rawSubjectKey : null;
        }

        if ($payload !== null) {
            if ($form !== null) {
                $submissionConfig = $this->resolveSubmissionConfig($form);
                if ($submissionConfig === null || $submissionConfig->storePayload) {
                    $resolvedNodes = $nodes ?? $form->resolvedSchema();
                    $filteredPayload = $payload;
                    $this->pruneExcludedValues($resolvedNodes, $payload, $filteredPayload, null);
                    $submission->payload = $filteredPayload;
                }
            } elseif ($submission->payload !== null) {
                $submission->payload = $payload;
            }
        }

        $submission->save();

        $this->refreshRemembered($submission);

        if ($dispatchEvent) {
            $container = $this->container ?? IlluminateContainer::getInstance();
            $this->dispatch($container, new SubmissionProcessed($submission));
        }

        return $submission;
    }

    public function markFailed(
        FormSubmission $submission,
        ?Throwable $exception = null,
        bool $dispatchEvent = true,
        bool $persist = true,
    ): FormSubmission {
        $submission->processing_status = 'failed';
        if ($persist) {
            $submission->save();
        }

        $this->refreshRemembered($submission);

        if ($dispatchEvent) {
            $container = $this->container ?? IlluminateContainer::getInstance();
            $errorCode = $exception instanceof FormBuilderException ? $exception->errorCode : null;
            $this->dispatch($container, new SubmissionProcessingFailed(
                submission: $submission,
                errorClass: $exception !== null ? $exception::class : null,
                errorCode: $errorCode,
            ));
        }

        return $submission;
    }

    public function delete(FormSubmission $submission, bool $permanent = false, bool $dispatchEvent = true): bool
    {
        $deleted = $permanent ? $submission->forceDelete() : $submission->delete();
        if ($deleted === true) {
            if ($this->lastRecorded !== null && $this->lastRecorded->id === $submission->id) {
                $this->lastRecorded = $submission;
            }

            if (isset($this->lastRecordedByForm[$submission->form_key]) && $this->lastRecordedByForm[$submission->form_key]->id === $submission->id) {
                $this->lastRecordedByForm[$submission->form_key] = $submission;
            }

            if ($dispatchEvent) {
                $container = $this->container ?? IlluminateContainer::getInstance();
                $this->dispatch($container, new SubmissionDeleted($submission, $permanent));
            }
        }

        return $deleted === true;
    }

    public function lastRecorded(?string $formKey = null): ?FormSubmission
    {
        if ($formKey === null || $formKey === '') {
            return $this->lastRecorded;
        }

        return $this->lastRecordedByForm[$formKey] ?? null;
    }

    public function forgetLastRecorded(?string $formKey = null): void
    {
        if ($formKey === null || $formKey === '') {
            $this->lastRecorded = null;
            $this->lastRecordedByForm = [];

            return;
        }

        unset($this->lastRecordedByForm[$formKey]);
        if ($this->lastRecorded !== null && $this->lastRecorded->form_key === $formKey) {
            $this->lastRecorded = null;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws ReferenceCollisionException
     */
    private function insertWithReferenceRetry(
        string $formKey,
        ?string $tenantId,
        string $prefix,
        int $maxAttempts,
        ReferenceGeneratorContract $generator,
        array $attributes,
    ): FormSubmission {
        $lastException = null;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $reference = $generator->generate(new ReferenceContext(
                formKey: $formKey,
                tenantId: $tenantId,
                prefix: $prefix,
                attempt: $attempt,
            ));

            if ($reference === '' || strlen($reference) > 32) {
                throw new InvalidArgumentException('Generated submission reference must be between 1 and 32 characters.');
            }

            $submission = new FormSubmission;
            $submission->fill([...$attributes, 'reference' => $reference]);

            try {
                // Wrap in a nested transaction (SAVEPOINT on PostgreSQL) so a unique collision never aborts an outer submit transaction.
                $submission->getConnection()->transaction(static function () use ($submission): void {
                    $submission->save();
                });

                return $submission;
            } catch (QueryException $exception) {
                if (! $this->isReferenceCollision($exception)) {
                    throw $exception;
                }

                $lastException = $exception;
            }
        }

        throw ReferenceCollisionException::exhausted($formKey, $maxAttempts, $lastException);
    }

    private function isReferenceCollision(QueryException $exception): bool
    {
        $errorInfo = is_array($exception->errorInfo) ? $exception->errorInfo : null;
        $sqlState = is_string($errorInfo[0] ?? null)
            ? $errorInfo[0]
            : (string) $exception->getCode();

        $isUnique = $exception instanceof UniqueConstraintViolationException
            || in_array($sqlState, ['23000', '23505'], true);

        if (! $isUnique) {
            return false;
        }

        // Inspect only the driver error message; QueryException::getMessage() appends the SQL
        // column list (which always includes "idempotency_key" on insert) and bound values.
        $driverMessage = $errorInfo[2] ?? null;
        if (is_string($driverMessage) && $driverMessage !== '') {
            $rawMessage = $driverMessage;
        } else {
            $previousMessage = $exception->getPrevious()?->getMessage();
            if ($previousMessage !== null && $previousMessage !== '') {
                $rawMessage = $previousMessage;
            } else {
                $fullMessage = $exception->getMessage();
                $connectionPos = stripos($fullMessage, ' (connection:');
                $rawMessage = $connectionPos !== false ? substr($fullMessage, 0, $connectionPos) : $fullMessage;
            }
        }

        $message = strtolower($rawMessage);

        return preg_match(
            '/\b(?:unique constraint failed:\s*(?:index\s+)?|for key\s+|violates unique constraint\s+)[\'"`]?(?:[a-z0-9_$-]+\.)*(?:[a-z0-9_$-]+_reference_unique|reference_unique|reference)[\'"`]?(?:\s|$)/',
            $message,
        ) === 1 || preg_match('/\bkey\s*\(\s*reference\s*\)\s*=/', $message) === 1;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $rootValues
     * @param  array<string, mixed>  $targetValues
     */
    private function pruneExcludedValues(
        array $nodes,
        array $rootValues,
        array &$targetValues,
        ?string $prefix,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $rows = PathResolver::get($targetValues, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();

                foreach ($rows as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $rowType = $row[$typeKey] ?? null;
                    if (! is_string($rowType)) {
                        continue;
                    }

                    $block = $node->getBlock($rowType);
                    $rowData = $row[$dataKey] ?? null;
                    if ($block === null || ! is_array($rowData)) {
                        continue;
                    }

                    /** @var array<string, mixed> $rowData */
                    $this->pruneExcludedValues($block->getSchema(), $rootValues, $rowData, null);
                    $row[$dataKey] = $rowData;
                    $rows[$rowIndex] = $row;
                }

                PathResolver::set($targetValues, $containerPath, $rows);

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $rows = PathResolver::get($targetValues, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $repeaterChildren = [...$node->getChildren(), ...$node->getPivotSchema()];

                foreach ($rows as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $row */
                    $this->pruneExcludedValues(
                        nodes: $repeaterChildren,
                        rootValues: $rootValues,
                        targetValues: $row,
                        prefix: null,
                    );
                    $rows[$rowIndex] = $row;
                }

                PathResolver::set($targetValues, $containerPath, $rows);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->pruneExcludedValues(
                    nodes: $node->getChildren(),
                    rootValues: $rootValues,
                    targetValues: $targetValues,
                    prefix: $nextPrefix,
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

            $excludedByFlag = method_exists($node, 'isExcludedFromSubmissionStore')
                && $node->isExcludedFromSubmissionStore() === true;

            if (
                $node instanceof PasswordInput
                || $excludedByFlag
                || ! $node->shouldSave($rootValues)
            ) {
                if (str_contains($path, '*')) {
                    $targetValues = PathResolver::forgetAtPaths($targetValues, [$path]);
                } else {
                    PathResolver::forget($targetValues, $path);
                }
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $values
     * @return array<string, array<string, string>>
     */
    private function buildDisplaySnapshot(array $nodes, array $values): array
    {
        /** @var array<string, array<string, string>> $snapshot */
        $snapshot = [];
        $this->collectDisplaySnapshot($nodes, $values, null, $snapshot);

        return $snapshot;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $values
     * @param  array<string, array<string, string>>  $snapshot
     */
    private function collectDisplaySnapshot(array $nodes, array $values, ?string $prefix, array &$snapshot): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder || $node instanceof Repeater) {
                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectDisplaySnapshot($node->getChildren(), $values, $nextPrefix, $snapshot);

                continue;
            }

            if (! $node instanceof AbstractOptionField) {
                continue;
            }

            $options = $node->getOptions();
            if ($options === []) {
                continue;
            }

            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            if ($path === '' || ! PathResolver::exists($values, $path)) {
                continue;
            }

            /** @var array<string, string> $optionMap */
            $optionMap = [];
            foreach ($options as $option) {
                $optionMap[(string) $option->value] = $option->label;
            }

            $selected = PathResolver::get($values, $path);
            $selectedList = is_array($selected) ? $selected : [$selected];
            /** @var array<string, string> $resolved */
            $resolved = [];

            foreach ($selectedList as $item) {
                if (is_int($item) || is_string($item)) {
                    $key = (string) $item;
                    if (array_key_exists($key, $optionMap)) {
                        $resolved[$key] = $optionMap[$key];
                    }
                }
            }

            if ($resolved !== []) {
                $snapshot[$path] = $resolved;
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $values
     */
    private function extractGuestEmail(array $nodes, array $values, ?string $configuredField): ?string
    {
        $candidatePath = $configuredField;
        if ($candidatePath === null || $candidatePath === '') {
            $candidatePath = $this->findFirstEmailFieldPath($nodes, null);
        }

        if ($candidatePath === null || $candidatePath === '' || ! PathResolver::exists($values, $candidatePath)) {
            return null;
        }

        $raw = PathResolver::get($values, $candidatePath);
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $trimmed;
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function findFirstEmailFieldPath(array $nodes, ?string $prefix): ?string
    {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder || $node instanceof Repeater) {
                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $found = $this->findFirstEmailFieldPath($node->getChildren(), $nextPrefix);
                if ($found !== null) {
                    return $found;
                }

                continue;
            }

            if (! $node instanceof TextInput) {
                continue;
            }

            $rules = $node->getRules([]);
            if (in_array('email', $rules, true)) {
                return CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function buildMeta(array $meta, ?Request $request): array
    {
        $resolved = $meta;
        unset($resolved['ip'], $resolved['ip_address']);

        if (! array_key_exists('source', $resolved) || ! is_string($resolved['source']) || trim($resolved['source']) === '') {
            $resolved['source'] = 'web';
        }

        if ($request !== null) {
            $ip = $request->ip();
            if (is_string($ip) && $ip !== '') {
                $ipKey = KeyDerivation::deriveKey(KeyDerivation::INFO_IP_HASH);
                $resolved['ip_hash'] = hash_hmac('sha256', $ip, $ipKey);
            }

            $userAgent = $request->userAgent();
            if (is_string($userAgent) && $userAgent !== '') {
                $resolved['user_agent'] = Str::substr($userAgent, 0, self::MAX_USER_AGENT_LENGTH, 'UTF-8');
            }
        }

        return $resolved;
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function extractSubmitterMorph(?Authenticatable $submitter): array
    {
        if ($submitter === null) {
            return [null, null];
        }

        if ($submitter instanceof Model) {
            $key = $submitter->getKey();

            return [
                $submitter->getMorphClass(),
                is_int($key) || is_string($key) ? (string) $key : null,
            ];
        }

        $identifier = $submitter->getAuthIdentifier();

        return [
            $submitter::class,
            is_int($identifier) || is_string($identifier) ? (string) $identifier : null,
        ];
    }

    private function rememberRecorded(FormSubmission $submission): void
    {
        $this->lastRecorded = $submission;
        $this->lastRecordedByForm[$submission->form_key] = $submission;
    }

    private function refreshRemembered(FormSubmission $submission): void
    {
        if ($this->lastRecorded !== null && $this->lastRecorded->id === $submission->id) {
            $this->lastRecorded = $submission;
        }

        if (isset($this->lastRecordedByForm[$submission->form_key]) && $this->lastRecordedByForm[$submission->form_key]->id === $submission->id) {
            $this->lastRecordedByForm[$submission->form_key] = $submission;
        }
    }

    private function resolveSubmissionConfig(AbstractForm $form): ?SubmissionConfig
    {
        return $form->getConfig()->getSubmissionConfig();
    }

    private function resolveIndexer(Container $container): SubmissionIndexer
    {
        if ($this->indexer !== null) {
            return $this->indexer;
        }

        return $container->bound(SubmissionIndexer::class)
            ? $container->make(SubmissionIndexer::class)
            : new SubmissionIndexer;
    }

    private function resolveSchemaArchive(Container $container): SchemaArchiveContract
    {
        if ($this->schemaArchive !== null) {
            return $this->schemaArchive;
        }

        return $container->bound(SchemaArchiveContract::class)
            ? $container->make(SchemaArchiveContract::class)
            : new SchemaArchive($container);
    }

    private function resolveReferenceGenerator(Container $container): ReferenceGeneratorContract
    {
        if ($this->referenceGenerator !== null) {
            return $this->referenceGenerator;
        }

        if ($container->bound(ReferenceGeneratorContract::class)) {
            return $container->make(ReferenceGeneratorContract::class);
        }

        $configured = $container->bound('config')
            ? $container->make('config')->get('form-builder.submissions.reference.generator', 'random')
            : 'random';

        if (! is_string($configured) || $configured === '' || $configured === 'random') {
            return new RandomReferenceGenerator;
        }

        if (! class_exists($configured) || ! is_a($configured, ReferenceGeneratorContract::class, true)) {
            throw new InvalidArgumentException(
                "Configured reference generator [{$configured}] must implement ".ReferenceGeneratorContract::class.'.',
            );
        }

        $instance = $container->make($configured);
        if (! $instance instanceof ReferenceGeneratorContract) {
            throw new InvalidArgumentException(
                "Configured reference generator [{$configured}] must implement ".ReferenceGeneratorContract::class.'.',
            );
        }

        return $instance;
    }

    private function resolveTenantId(Container $container, ?Request $request): ?string
    {
        $tenantContext = $container->bound(TenantContext::class)
            ? $container->make(TenantContext::class)
            : new TenantContext($container);

        return $tenantContext->resolveNormalized($request);
    }

    private function defaultPrefix(Container $container): string
    {
        if (! $container->bound('config')) {
            return self::DEFAULT_PREFIX;
        }

        $configured = $container->make('config')->get('form-builder.submissions.reference.prefix', self::DEFAULT_PREFIX);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_PREFIX;
    }

    private function maxAttempts(Container $container): int
    {
        if (! $container->bound('config')) {
            return self::DEFAULT_MAX_ATTEMPTS;
        }

        $configured = $container->make('config')->get('form-builder.submissions.reference.max_attempts', self::DEFAULT_MAX_ATTEMPTS);

        if (is_int($configured) && $configured >= 1) {
            return $configured;
        }

        return is_numeric($configured) && (int) $configured >= 1
            ? (int) $configured
            : self::DEFAULT_MAX_ATTEMPTS;
    }

    private function resolveLocale(Container $container): ?string
    {
        if (! $container->bound('config')) {
            return null;
        }

        $locale = $container->make('config')->get('app.locale');

        return is_string($locale) && trim($locale) !== '' ? trim($locale) : null;
    }

    private function dispatch(Container $container, object $event): void
    {
        if (! $container->bound('events')) {
            return;
        }

        $container->make('events')->dispatch($event);
    }
}
