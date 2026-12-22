<?php

declare(strict_types=1);

namespace Eidos\Forms\Duplicates;

use Eidos\Forms\Events\DuplicateSuspected;
use Eidos\Forms\Jobs\RunSilentDuplicateCheckJob;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Validation\ActionableError;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DuplicateDetectionService
{
    private const DEFAULT_CACHE_TTL = 60;

    private const DEFAULT_MAX_CANDIDATES = 200;

    private const DEFAULT_STAFF_MESSAGE = 'A record with matching details already exists.';

    private const DEFAULT_VERIFIED_GUEST_MESSAGE = 'You may already have an account. Sign in instead?';

    private readonly Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function canReveal(DuplicateCheck $check, ?Authenticatable $user): bool
    {
        $ability = $check->getRevealAbility();
        if ($ability === null || $user === null) {
            return false;
        }

        if (! $this->container->bound(GateContract::class)) {
            return false;
        }

        return $this->container->make(GateContract::class)->forUser($user)->allows($ability);
    }

    public function shouldExposeLiveCheck(
        DuplicateCheck $check,
        ?Authenticatable $user,
        bool $fieldVerified = false,
    ): bool {
        if ($this->canReveal($check, $user)) {
            return true;
        }

        return $check->getGuestBehavior() === DuplicateGuestBehavior::VerifiedOnly && $fieldVerified;
    }

    /**
     * Evaluate a duplicate check while enforcing zero-query Precognition isolation for Silent guests.
     *
     * @param  array<string, mixed>  $rawValues  Raw values keyed by field path.
     * @return array{
     *     matched: bool,
     *     field: string,
     *     message: string|null,
     *     warning: string|ActionableError|null,
     *     mode: string,
     *     candidates: list<array{key: int|string, score: float}>,
     *     label: string|null,
     *     action: array{label: string, url: string|null, method: 'get'|'post', event: string|null, external: bool}|null,
     *     matcher: string,
     *     skipped: bool,
     *     shouldQueueSilent: bool,
     * }
     */
    public function evaluate(
        DuplicateCheck $check,
        string $formKey,
        string $fieldPath,
        array $rawValues,
        int|string|null $tenantId = null,
        ?Authenticatable $user = null,
        int|string|null $ignoreKey = null,
        bool $isPrecognition = false,
        bool $fieldVerified = false,
    ): array {
        $attachField = $check->getAttachTo() ?? $fieldPath;
        $matcher = $check->getMatcher();
        $matcherName = $matcher instanceof Matcher ? $matcher->getType() : $matcher::class;
        $mode = $check->getEnforcement()->value;
        $canReveal = $this->canReveal($check, $user);

        if (! $canReveal) {
            if ($check->getGuestBehavior() === DuplicateGuestBehavior::Silent) {
                return [
                    'matched' => false,
                    'field' => $attachField,
                    'message' => null,
                    'warning' => null,
                    'mode' => $mode,
                    'candidates' => [],
                    'label' => null,
                    'action' => null,
                    'matcher' => $matcherName,
                    'skipped' => true,
                    'shouldQueueSilent' => ! $isPrecognition,
                ];
            }

            if (! $fieldVerified) {
                return $this->emptyResult($attachField, $mode, $matcherName, skipped: true);
            }
        }

        $fields = $check->getFields();
        if ($fields === []) {
            $fields = [$fieldPath];
        }

        $normalizedValues = $this->normalizeValues($check, $fields, $rawValues);
        if ($this->allValuesEmpty($normalizedValues)) {
            return $this->emptyResult($attachField, $mode, $matcherName, skipped: true);
        }

        $cacheKey = $this->buildCacheKey(
            check: $check,
            formKey: $formKey,
            fields: $fields,
            normalizedValues: $normalizedValues,
            tenantId: $tenantId,
            user: $user,
            ignoreKey: $ignoreKey,
            canReveal: $canReveal,
        );
        $ttl = $this->cacheTtlSeconds();

        if ($ttl > 0 && $this->container->bound(CacheRepository::class)) {
            $cached = $this->container->make(CacheRepository::class)->get($cacheKey);
            if (is_array($cached) && array_key_exists('matched', $cached)) {
                return $this->hydrateCachedResult($cached, $attachField, $mode, $matcherName, $canReveal);
            }
        }

        $matches = $this->findMatches(
            check: $check,
            formKey: $formKey,
            fieldPath: $attachField,
            normalizedValues: $normalizedValues,
            tenantId: $tenantId,
            user: $user,
            ignoreKey: $ignoreKey,
        );

        $matched = $matches !== [];
        $label = null;
        $action = null;
        $message = null;
        $warning = null;
        $candidateSummaries = [];

        if ($matched) {
            if ($canReveal) {
                $top = $matches[0];
                $label = $check->resolveLabel($top['candidate']);
                $action = $check->resolveAction($top['candidate']);
                $baseMessage = $check->getMessage() ?? self::DEFAULT_STAFF_MESSAGE;
                $message = $label !== null ? "{$baseMessage} ({$label})" : $baseMessage;
                $warning = $this->buildWarning($message, $action);

                foreach ($matches as $entry) {
                    $candidateSummaries[] = [
                        'key' => $entry['candidate']->key,
                        'score' => $entry['score'],
                    ];
                }
            } else {
                // VerifiedOnly guests never receive record details, labels, or candidate keys.
                $message = self::DEFAULT_VERIFIED_GUEST_MESSAGE;
                $warning = $message;
            }
        }

        $cachePayload = [
            'matched' => $matched,
            'message' => $message,
            'label' => $label,
            'action' => $action,
            'candidates' => $candidateSummaries,
        ];

        if ($ttl > 0 && $this->container->bound(CacheRepository::class)) {
            $this->container->make(CacheRepository::class)->put($cacheKey, $cachePayload, $ttl);
        }

        return [
            'matched' => $matched,
            'field' => $attachField,
            'message' => $message,
            'warning' => $warning,
            'mode' => $mode,
            'candidates' => $candidateSummaries,
            'label' => $label,
            'action' => $action,
            'matcher' => $matcherName,
            'skipped' => false,
            'shouldQueueSilent' => false,
        ];
    }

    /**
     * Dispatch a scalar-only post-submit silent duplicate check job.
     *
     * @param  array<string, mixed>  $rawValues
     */
    public function dispatchSilentCheck(
        DuplicateCheck $check,
        string $formKey,
        string $fieldPath,
        array $rawValues,
        int|string|null $tenantId = null,
        ?string $submissionId = null,
        int|string|null $ignoreKey = null,
        ?string $checkName = null,
    ): void {
        $fields = $check->getFields();
        if ($fields === []) {
            $fields = [$fieldPath];
        }

        $normalizedValues = $this->normalizeValues($check, $fields, $rawValues);
        if ($this->allValuesEmpty($normalizedValues)) {
            return;
        }

        $job = new RunSilentDuplicateCheckJob(
            formKey: $formKey,
            fieldPath: $fieldPath,
            values: $normalizedValues,
            tenantId: TenantContext::normalize($tenantId),
            submissionId: $submissionId,
            ignoreKey: $ignoreKey,
            checkName: $checkName,
        );

        $queue = $this->configuredQueue();
        if ($queue !== null) {
            $job->onQueue($queue);
        }

        $job->afterCommit();

        if ($this->container->bound(BusDispatcher::class)) {
            $this->container->make(BusDispatcher::class)->dispatch($job);

            return;
        }

        dispatch($job);
    }

    /**
     * Execute a silent post-submit duplicate check off the HTTP request path.
     *
     * @param  array<string, mixed>  $normalizedValues
     * @return list<array{key: int|string, score: float}>
     */
    public function runSilentCheck(
        DuplicateCheck $check,
        string $formKey,
        string $fieldPath,
        array $normalizedValues,
        int|string|null $tenantId = null,
        ?string $submissionId = null,
        int|string|null $ignoreKey = null,
    ): array {
        if ($this->allValuesEmpty($normalizedValues)) {
            return [];
        }

        $attachField = $check->getAttachTo() ?? $fieldPath;
        $matcher = $check->getMatcher();
        $matcherName = $matcher instanceof Matcher ? $matcher->getType() : $matcher::class;

        $matches = $this->findMatches(
            check: $check,
            formKey: $formKey,
            fieldPath: $attachField,
            normalizedValues: $normalizedValues,
            tenantId: $tenantId,
            user: null,
            ignoreKey: $ignoreKey,
        );

        $summaries = [];
        foreach ($matches as $entry) {
            $summaries[] = [
                'key' => $entry['candidate']->key,
                'score' => $entry['score'],
            ];
        }

        $checkKey = $attachField.'|'.$matcherName;
        $shouldDispatch = $this->persistSubmissionMeta($submissionId, $tenantId, $checkKey, [
            'suspected' => $summaries !== [],
            'matched_count' => count($summaries),
            'matcher' => $matcherName,
        ]);

        if ($shouldDispatch && $summaries !== []) {
            $this->dispatchEvent(new DuplicateSuspected(
                formKey: $formKey,
                tenantId: $tenantId,
                submissionId: $submissionId,
                field: $attachField,
                candidates: $summaries,
            ));
        }

        return $summaries;
    }

    /**
     * @param  array<string, mixed>  $normalizedValues
     * @return list<array{candidate: DuplicateCandidate, score: float}>
     */
    private function findMatches(
        DuplicateCheck $check,
        string $formKey,
        string $fieldPath,
        array $normalizedValues,
        int|string|null $tenantId,
        ?Authenticatable $user,
        int|string|null $ignoreKey,
    ): array {
        $maxCandidates = $this->maxCandidates();
        $query = new DuplicateQuery(
            values: $normalizedValues,
            formKey: $formKey,
            tenantId: $tenantId,
            user: $user,
            ignoreKey: $ignoreKey,
            limit: $maxCandidates + 1,
        );

        $lookup = $check->resolveLookup($this->container);
        $rawCandidates = $lookup->candidates($query);

        $bounded = [];
        $truncated = false;
        foreach ($rawCandidates as $candidate) {
            if (count($bounded) >= $maxCandidates) {
                $truncated = true;
                break;
            }

            $bounded[] = $candidate;
        }

        if ($truncated) {
            $this->logWarning('Duplicate lookup exceeded max_candidates cap and was truncated.', [
                'form_key' => $formKey,
                'field' => $fieldPath,
                'max_candidates' => $maxCandidates,
                'tenant_id' => $tenantId,
            ]);
        }

        $matcher = $check->getMatcher();
        $threshold = $matcher instanceof Matcher ? $matcher->getThreshold() : 1.0;
        $matches = [];

        foreach ($bounded as $candidate) {
            $score = $matcher->similarity($normalizedValues, $candidate->values);
            if ($score >= $threshold) {
                $matches[] = [
                    'candidate' => $candidate,
                    'score' => round($score, 6),
                ];
            }
        }

        usort(
            $matches,
            static fn (array $a, array $b): int => $b['score'] <=> $a['score'],
        );

        return $matches;
    }

    /**
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $rawValues
     * @return array<string, mixed>
     */
    private function normalizeValues(DuplicateCheck $check, array $fields, array $rawValues): array
    {
        $matcher = $check->getMatcher();
        $normalized = [];

        foreach ($fields as $field) {
            $normalized[$field] = $matcher->normalize($field, $rawValues[$field] ?? null);
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function allValuesEmpty(array $values): bool
    {
        if ($values === []) {
            return true;
        }

        foreach ($values as $value) {
            if ($value !== null && $value !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $normalizedValues
     */
    private function buildCacheKey(
        DuplicateCheck $check,
        string $formKey,
        array $fields,
        array $normalizedValues,
        int|string|null $tenantId,
        ?Authenticatable $user,
        int|string|null $ignoreKey,
        bool $canReveal,
    ): string {
        $tenantScope = TenantContext::normalize($tenantId) ?? '_global';
        $sortedFields = $fields;
        sort($sortedFields);
        $fieldsHash = substr(hash('sha256', implode('|', $sortedFields)), 0, 16);
        $encodedValues = json_encode($normalizedValues, JSON_THROW_ON_ERROR);
        $valueHash = hash('sha256', $encodedValues);

        $key = "fb:dup:{$tenantScope}:{$formKey}:{$fieldsHash}:{$valueHash}";

        if ($ignoreKey !== null) {
            $key .= ':ign:'.substr(hash('sha256', (string) $ignoreKey), 0, 16);
        }

        if ($check->isViewerDependent() || ! $canReveal) {
            if ($user !== null) {
                $authId = $user->getAuthIdentifier();
                $authIdString = is_int($authId) || is_string($authId) ? (string) $authId : '';
                $viewerIdentifier = $user::class.':'.$authIdString;
            } else {
                $viewerIdentifier = 'guest';
            }

            $modeTag = $canReveal ? 'rev' : 'vo';
            $viewerScopeHash = substr(hash('sha256', $modeTag.'|'.$viewerIdentifier), 0, 16);
            $key .= ":{$viewerScopeHash}";
        }

        return $key;
    }

    /**
     * @param  array<array-key, mixed>  $cached
     * @return array{
     *     matched: bool,
     *     field: string,
     *     message: string|null,
     *     warning: string|ActionableError|null,
     *     mode: string,
     *     candidates: list<array{key: int|string, score: float}>,
     *     label: string|null,
     *     action: array{label: string, url: string|null, method: 'get'|'post', event: string|null, external: bool}|null,
     *     matcher: string,
     *     skipped: bool,
     *     shouldQueueSilent: bool,
     * }
     */
    private function hydrateCachedResult(
        array $cached,
        string $attachField,
        string $mode,
        string $matcherName,
        bool $canReveal,
    ): array {
        $matched = ($cached['matched'] ?? false) === true;
        $message = $matched && isset($cached['message']) && is_string($cached['message'])
            ? $cached['message']
            : null;
        $label = $matched && $canReveal && isset($cached['label']) && is_string($cached['label'])
            ? $cached['label']
            : null;

        /** @var array{label: string, url: string|null, method: 'get'|'post', event: string|null, external: bool}|null $action */
        $action = null;
        if ($matched && $canReveal && isset($cached['action']) && is_array($cached['action'])) {
            $rawAction = $cached['action'];
            if (isset($rawAction['label']) && is_string($rawAction['label'])) {
                $action = [
                    'label' => $rawAction['label'],
                    'url' => isset($rawAction['url']) && is_string($rawAction['url']) ? $rawAction['url'] : null,
                    'method' => ($rawAction['method'] ?? 'get') === 'post' ? 'post' : 'get',
                    'event' => isset($rawAction['event']) && is_string($rawAction['event']) ? $rawAction['event'] : null,
                    'external' => ($rawAction['external'] ?? false) === true,
                ];
            }
        }

        $candidates = [];
        if ($matched && $canReveal && isset($cached['candidates']) && is_array($cached['candidates'])) {
            foreach ($cached['candidates'] as $entry) {
                if (
                    is_array($entry)
                    && isset($entry['key'], $entry['score'])
                    && (is_int($entry['key']) || is_string($entry['key']))
                    && (is_int($entry['score']) || is_float($entry['score']))
                ) {
                    $candidates[] = [
                        'key' => $entry['key'],
                        'score' => (float) $entry['score'],
                    ];
                }
            }
        }

        $warning = $message !== null ? $this->buildWarning($message, $action) : null;

        return [
            'matched' => $matched,
            'field' => $attachField,
            'message' => $message,
            'warning' => $warning,
            'mode' => $mode,
            'candidates' => $candidates,
            'label' => $label,
            'action' => $action,
            'matcher' => $matcherName,
            'skipped' => false,
            'shouldQueueSilent' => false,
        ];
    }

    /**
     * @param  array{label: string, url: string|null, method: 'get'|'post', event: string|null, external: bool}|null  $action
     */
    private function buildWarning(string $message, ?array $action): string|ActionableError
    {
        if ($action === null) {
            return $message;
        }

        return ActionableError::make($message)->action(
            label: $action['label'],
            url: $action['url'],
            method: $action['method'],
            event: $action['event'],
            external: $action['external'],
        );
    }

    /**
     * @return array{
     *     matched: bool,
     *     field: string,
     *     message: string|null,
     *     warning: string|ActionableError|null,
     *     mode: string,
     *     candidates: list<array{key: int|string, score: float}>,
     *     label: string|null,
     *     action: array{label: string, url: string|null, method: 'get'|'post', event: string|null, external: bool}|null,
     *     matcher: string,
     *     skipped: bool,
     *     shouldQueueSilent: bool,
     * }
     */
    private function emptyResult(string $field, string $mode, string $matcherName, bool $skipped): array
    {
        return [
            'matched' => false,
            'field' => $field,
            'message' => null,
            'warning' => null,
            'mode' => $mode,
            'candidates' => [],
            'label' => null,
            'action' => null,
            'matcher' => $matcherName,
            'skipped' => $skipped,
            'shouldQueueSilent' => false,
        ];
    }

    /**
     * Persist per-check duplicate metadata atomically under a row lock.
     *
     * Returns true when the caller should dispatch DuplicateSuspected (i.e. matched and not previously recorded for this check).
     *
     * @param  array{suspected: bool, matched_count: int, matcher: string}  $duplicateMeta
     */
    private function persistSubmissionMeta(
        ?string $submissionId,
        int|string|null $tenantId,
        string $checkKey,
        array $duplicateMeta,
    ): bool {
        if ($submissionId === null || trim($submissionId) === '') {
            return $duplicateMeta['suspected'];
        }

        try {
            /** @var bool $shouldDispatch */
            $shouldDispatch = DB::transaction(static function () use ($submissionId, $tenantId, $checkKey, $duplicateMeta): bool {
                $submission = FormSubmission::query()
                    ->forTenant($tenantId)
                    ->whereKey($submissionId)
                    ->lockForUpdate()
                    ->first();

                if (! $submission instanceof FormSubmission) {
                    return $duplicateMeta['suspected'];
                }

                $rawMeta = $submission->getAttribute('meta');
                /** @var array<string, mixed> $meta */
                $meta = is_array($rawMeta) ? $rawMeta : [];

                $existingDuplicates = is_array($meta['duplicates'] ?? null) ? $meta['duplicates'] : [];
                /** @var array<string, array{suspected: bool, matched_count: int, matcher: string}> $checks */
                $checks = is_array($existingDuplicates['checks'] ?? null) ? $existingDuplicates['checks'] : [];

                $previousForCheck = $checks[$checkKey] ?? null;
                $alreadySuspectedForCheck = is_array($previousForCheck) && ($previousForCheck['suspected'] ?? false) === true;

                $checks[$checkKey] = $duplicateMeta;

                $anySuspected = false;
                $totalMatched = 0;
                foreach ($checks as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }

                    if (($entry['suspected'] ?? false) === true) {
                        $anySuspected = true;
                    }

                    if (isset($entry['matched_count']) && is_numeric($entry['matched_count'])) {
                        $totalMatched += (int) $entry['matched_count'];
                    }
                }

                $meta['duplicates'] = [
                    'suspected' => $anySuspected,
                    'matched_count' => $totalMatched,
                    'matcher' => $duplicateMeta['matcher'],
                    'checks' => $checks,
                ];

                $submission->forceFill(['meta' => $meta])->save();

                return $duplicateMeta['suspected'] && ! $alreadySuspectedForCheck;
            });

            return $shouldDispatch;
        } catch (Throwable $exception) {
            $this->logWarning('Failed to persist duplicate detection metadata on submission.', [
                'submission_id' => $submissionId,
                'tenant_id' => $tenantId,
                'exception' => $exception::class,
            ]);

            return $duplicateMeta['suspected'];
        }
    }

    private function cacheTtlSeconds(): int
    {
        if (! $this->container->bound('config')) {
            return self::DEFAULT_CACHE_TTL;
        }

        $value = $this->container->make('config')->get('form-builder.duplicates.cache_ttl', self::DEFAULT_CACHE_TTL);

        return is_numeric($value) ? max(0, (int) $value) : self::DEFAULT_CACHE_TTL;
    }

    private function maxCandidates(): int
    {
        if (! $this->container->bound('config')) {
            return self::DEFAULT_MAX_CANDIDATES;
        }

        $value = $this->container->make('config')->get('form-builder.duplicates.max_candidates', self::DEFAULT_MAX_CANDIDATES);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : self::DEFAULT_MAX_CANDIDATES;
    }

    private function configuredQueue(): ?string
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $value = $this->container->make('config')->get('form-builder.duplicates.queue');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound(EventDispatcher::class)) {
            return;
        }

        $this->container->make(EventDispatcher::class)->dispatch($event);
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
            // Logging failure must never disrupt duplicate detection.
        }
    }
}
