<?php

declare(strict_types=1);

namespace Eidos\Forms\Compliance;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\AnswerPiper;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

/**
 * Append-only consent and compliance audit snapshot recorder.
 *
 * Intentionally exposes no update or delete operations to enforce audit immutability.
 * Holds no mutable per-request state (safe for Laravel Octane).
 */
final class ConsentSnapshotRecorder
{
    private const MAX_USER_AGENT_LENGTH = 512;

    private readonly string $table;

    private readonly ?string $ipHashSalt;

    public function __construct(
        private readonly ?ConnectionResolverInterface $db = null,
        string $table = 'form_consent_snapshots',
        ?string $ipHashSalt = null,
    ) {
        $this->table = $table !== '' ? $table : 'form_consent_snapshots';
        $this->ipHashSalt = $ipHashSalt;
    }

    public function tableName(): string
    {
        return $this->table;
    }

    /**
     * Compute a salted HMAC-SHA256 digest of a client IP address.
     *
     * Raw IP addresses must never be persisted to consent audit storage.
     */
    public function hashIp(?string $ip, ?string $salt = null): string
    {
        $resolvedSalt = $this->resolveSalt($salt);

        return hash_hmac('sha256', (string) $ip, $resolvedSalt);
    }

    /**
     * Strip ASCII control characters, trim whitespace, and truncate to 512 UTF-8 characters.
     */
    public function truncateUserAgent(?string $userAgent): ?string
    {
        if ($userAgent === null) {
            return null;
        }

        $cleaned = preg_replace('/[\x00-\x1F\x7F]/', '', $userAgent);
        $trimmed = trim($cleaned ?? '');

        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, self::MAX_USER_AGENT_LENGTH, 'UTF-8');
    }

    /**
     * Collect consent checkbox entries from a schema tree using server-defined wording only.
     *
     * Client-submitted wording strings are never trusted; wording is interpolated strictly
     * against `$interpolationData` via `AnswerPiper::interpolate()`.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $submittedValues
     * @param  array<string, mixed>  $interpolationData
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $redactedPaths
     * @return list<array{field: string, accepted: bool, wording: string, label: string|null}>
     */
    public function collectConsents(
        array $nodes,
        array $submittedValues,
        array $interpolationData = [],
        array $authContext = [],
        array $redactedPaths = [],
    ): array {
        $hiddenPaths = (new HiddenStateCleaner)->hiddenPaths($nodes, $submittedValues, $authContext, isSubmit: true);
        /** @var array<string, true> $hiddenLookup */
        $hiddenLookup = [];
        foreach ($hiddenPaths as $hiddenPath) {
            if ($hiddenPath !== '') {
                $hiddenLookup[$hiddenPath] = true;
            }
        }

        /** @var list<array{field: string, accepted: bool, wording: string, label: string|null}> $collected */
        $collected = [];

        $this->walkNodes(
            nodes: $nodes,
            submittedValues: $submittedValues,
            interpolationData: $interpolationData,
            interpolationFrames: [],
            framePrefixes: [],
            currentPrefix: null,
            collected: $collected,
            authContext: $authContext,
            redactedPaths: $redactedPaths,
            hiddenLookup: $hiddenLookup,
        );

        return $collected;
    }

    /**
     * Persist an append-only consent snapshot row and return the immutable snapshot DTO.
     *
     * @param  list<array{field: string, accepted: bool, wording: string, label: string|null}>  $consents
     *
     * @throws JsonException
     */
    public function record(
        int|string|null $tenantId,
        string $formKey,
        string $formClass,
        int $formVersion,
        ?string $subjectType,
        int|string|null $subjectId,
        string $ownerKey,
        ?string $idempotencyKey,
        ?string $ipAddress,
        ?string $userAgent,
        array $consents,
        ?DateTimeInterface $submittedAt = null,
        ?string $connectionName = null,
        ?string $preHashedIp = null,
    ): ConsentSnapshot {
        $id = Str::orderedUuid()->toString();
        $tenantIdString = $tenantId !== null ? (string) $tenantId : null;
        $subjectIdString = $subjectId !== null ? (string) $subjectId : null;
        $normalizedIdempotencyKey = ($idempotencyKey !== null && $idempotencyKey !== '')
            ? $idempotencyKey
            : null;
        $ipHash = ($preHashedIp !== null && $preHashedIp !== '')
            ? $preHashedIp
            : $this->hashIp($ipAddress);
        $truncatedUserAgent = $this->truncateUserAgent($userAgent);
        $encodedConsents = json_encode(
            $consents,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        $submittedUtc = $submittedAt !== null
            ? CarbonImmutable::instance($submittedAt)->setTimezone('UTC')
            : CarbonImmutable::now('UTC');
        $dbTimestamp = $submittedUtc->format('Y-m-d H:i:s');
        $isoTimestamp = $submittedUtc->format(DateTimeInterface::ATOM);

        $this->resolveConnection($connectionName)->table($this->table)->insert([
            'id' => $id,
            'tenant_id' => $tenantIdString,
            'form_key' => $formKey,
            'form_class' => $formClass,
            'form_version' => $formVersion,
            'subject_type' => $subjectType,
            'subject_id' => $subjectIdString,
            'owner_key' => $ownerKey,
            'idempotency_key' => $normalizedIdempotencyKey,
            'ip_hash' => $ipHash,
            'user_agent' => $truncatedUserAgent,
            'consents' => $encodedConsents,
            'submitted_at_utc' => $dbTimestamp,
            'created_at' => $dbTimestamp,
        ]);

        return new ConsentSnapshot(
            id: $id,
            tenantId: $tenantId,
            formKey: $formKey,
            formClass: $formClass,
            formVersion: $formVersion,
            subjectType: $subjectType,
            subjectId: $subjectId,
            ownerKey: $ownerKey,
            idempotencyKey: $normalizedIdempotencyKey,
            ipHash: $ipHash,
            userAgent: $truncatedUserAgent,
            consents: $consents,
            submittedAtUtc: $isoTimestamp,
        );
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $submittedValues
     * @param  array<string, mixed>  $interpolationData
     * @param  list<array<string, mixed>>  $interpolationFrames
     * @param  list<string>  $framePrefixes
     * @param  list<array{field: string, accepted: bool, wording: string, label: string|null}>  $collected
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $redactedPaths
     * @param  array<string, true>  $hiddenLookup
     */
    private function walkNodes(
        array $nodes,
        array $submittedValues,
        array $interpolationData,
        array $interpolationFrames,
        array $framePrefixes,
        ?string $currentPrefix,
        array &$collected,
        array $authContext,
        array $redactedPaths,
        array $hiddenLookup,
    ): void {
        foreach ($nodes as $node) {
            if (! $this->nodeCanBeSeen($node, $authContext)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $this->walkBlockBuilder(
                    blockBuilder: $node,
                    submittedValues: $submittedValues,
                    interpolationData: $interpolationData,
                    interpolationFrames: $interpolationFrames,
                    framePrefixes: $framePrefixes,
                    currentPrefix: $currentPrefix,
                    collected: $collected,
                    authContext: $authContext,
                    redactedPaths: $redactedPaths,
                    hiddenLookup: $hiddenLookup,
                );

                continue;
            }

            if ($node instanceof ContainerContract && $this->isRepeater($node)) {
                $this->walkRepeater(
                    repeater: $node,
                    submittedValues: $submittedValues,
                    interpolationData: $interpolationData,
                    interpolationFrames: $interpolationFrames,
                    framePrefixes: $framePrefixes,
                    currentPrefix: $currentPrefix,
                    collected: $collected,
                    authContext: $authContext,
                    redactedPaths: $redactedPaths,
                    hiddenLookup: $hiddenLookup,
                );

                continue;
            }

            if ($node instanceof ContainerContract) {
                $nextPrefix = $this->joinPrefix($currentPrefix, $node->getPrefix());

                $this->walkNodes(
                    nodes: $node->getChildren(),
                    submittedValues: $submittedValues,
                    interpolationData: $interpolationData,
                    interpolationFrames: $interpolationFrames,
                    framePrefixes: $framePrefixes,
                    currentPrefix: $nextPrefix,
                    collected: $collected,
                    authContext: $authContext,
                    redactedPaths: $redactedPaths,
                    hiddenLookup: $hiddenLookup,
                );

                continue;
            }

            if (! $node instanceof Checkbox) {
                continue;
            }

            $entry = $this->extractCheckboxConsent(
                checkbox: $node,
                submittedValues: $submittedValues,
                interpolationData: $interpolationData,
                interpolationFrames: $interpolationFrames,
                framePrefixes: $framePrefixes,
                currentPrefix: $currentPrefix,
                redactedPaths: $redactedPaths,
                hiddenLookup: $hiddenLookup,
            );

            if ($entry !== null) {
                $collected[] = $entry;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $submittedValues
     * @param  array<string, mixed>  $interpolationData
     * @param  list<array<string, mixed>>  $interpolationFrames
     * @param  list<string>  $framePrefixes
     * @param  list<array{field: string, accepted: bool, wording: string, label: string|null}>  $collected
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $redactedPaths
     * @param  array<string, true>  $hiddenLookup
     */
    private function walkBlockBuilder(
        BlockBuilder $blockBuilder,
        array $submittedValues,
        array $interpolationData,
        array $interpolationFrames,
        array $framePrefixes,
        ?string $currentPrefix,
        array &$collected,
        array $authContext,
        array $redactedPaths,
        array $hiddenLookup,
    ): void {
        $containerPath = $this->joinPrefix($currentPrefix, $blockBuilder->getName());
        if ($containerPath === null || $this->isPathHidden($containerPath, $hiddenLookup)) {
            return;
        }

        $rows = PathResolver::get($submittedValues, $containerPath);
        if (! is_array($rows)) {
            return;
        }

        $typeKey = $blockBuilder->getTypeKey();
        $dataKey = $blockBuilder->getDataKey();

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $blockType = $row[$typeKey] ?? null;
            if (! is_string($blockType)) {
                continue;
            }

            $block = $blockBuilder->getBlock($blockType);
            if ($block === null || ! $block->canBeSeen($authContext)) {
                continue;
            }

            $nextPrefix = "{$containerPath}.{$index}.{$dataKey}";
            if ($this->isPathHidden($nextPrefix, $hiddenLookup)) {
                continue;
            }

            $nextInterpolationFrames = $this->pushInterpolationFrame(
                interpolationData: $interpolationData,
                interpolationFrames: $interpolationFrames,
                rowPath: $nextPrefix,
            );

            $this->walkNodes(
                nodes: $block->getSchema(),
                submittedValues: $submittedValues,
                interpolationData: $interpolationData,
                interpolationFrames: $nextInterpolationFrames,
                framePrefixes: [...$framePrefixes, $nextPrefix],
                currentPrefix: $nextPrefix,
                collected: $collected,
                authContext: $authContext,
                redactedPaths: $redactedPaths,
                hiddenLookup: $hiddenLookup,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $submittedValues
     * @param  array<string, mixed>  $interpolationData
     * @param  list<array<string, mixed>>  $interpolationFrames
     * @param  list<string>  $framePrefixes
     * @param  list<array{field: string, accepted: bool, wording: string, label: string|null}>  $collected
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $redactedPaths
     * @param  array<string, true>  $hiddenLookup
     */
    private function walkRepeater(
        ContainerContract $repeater,
        array $submittedValues,
        array $interpolationData,
        array $interpolationFrames,
        array $framePrefixes,
        ?string $currentPrefix,
        array &$collected,
        array $authContext,
        array $redactedPaths,
        array $hiddenLookup,
    ): void {
        $containerPath = $this->joinPrefix($currentPrefix, $repeater->getName());
        if ($containerPath === null || $this->isPathHidden($containerPath, $hiddenLookup)) {
            return;
        }

        $rows = PathResolver::get($submittedValues, $containerPath);
        if (! is_array($rows)) {
            return;
        }

        $repeaterNodes = $repeater instanceof Repeater
            ? [...$repeater->getChildren(), ...$repeater->getPivotSchema()]
            : $repeater->getChildren();

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $nextPrefix = "{$containerPath}.{$index}";
            if ($this->isPathHidden($nextPrefix, $hiddenLookup)) {
                continue;
            }

            $nextInterpolationFrames = $this->pushInterpolationFrame(
                interpolationData: $interpolationData,
                interpolationFrames: $interpolationFrames,
                rowPath: $nextPrefix,
            );

            $this->walkNodes(
                nodes: $repeaterNodes,
                submittedValues: $submittedValues,
                interpolationData: $interpolationData,
                interpolationFrames: $nextInterpolationFrames,
                framePrefixes: [...$framePrefixes, $nextPrefix],
                currentPrefix: $nextPrefix,
                collected: $collected,
                authContext: $authContext,
                redactedPaths: $redactedPaths,
                hiddenLookup: $hiddenLookup,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $submittedValues
     * @param  array<string, mixed>  $interpolationData
     * @param  list<array<string, mixed>>  $interpolationFrames
     * @param  list<string>  $framePrefixes
     * @param  list<string>  $redactedPaths
     * @param  array<string, true>  $hiddenLookup
     * @return array{field: string, accepted: bool, wording: string, label: string|null}|null
     */
    private function extractCheckboxConsent(
        Checkbox $checkbox,
        array $submittedValues,
        array $interpolationData,
        array $interpolationFrames,
        array $framePrefixes,
        ?string $currentPrefix,
        array $redactedPaths,
        array $hiddenLookup,
    ): ?array {
        $path = $this->resolveFieldPath($checkbox, $currentPrefix);
        if ($path === '' || $this->isPathHidden($path, $hiddenLookup)) {
            return null;
        }

        $serialized = $checkbox->toArray(['path' => $path]);
        $props = is_array($serialized['props'] ?? null) ? $serialized['props'] : [];

        $shouldCapture = $checkbox->shouldCaptureConsentSnapshot()
            || (($props['captureConsentSnapshot'] ?? false) === true);

        if (! $shouldCapture) {
            return null;
        }

        $rawLabel = isset($serialized['label']) && is_string($serialized['label']) && $serialized['label'] !== ''
            ? $serialized['label']
            : null;
        $rawHint = isset($serialized['hint']) && is_string($serialized['hint']) && $serialized['hint'] !== ''
            ? $serialized['hint']
            : null;
        $rawConsentText = isset($props['consentText']) && is_string($props['consentText']) && $props['consentText'] !== ''
            ? $props['consentText']
            : null;

        $template = $rawConsentText ?? $rawLabel ?? $rawHint ?? '';
        $wording = AnswerPiper::interpolate(
            template: $template,
            state: $interpolationData,
            frames: $interpolationFrames,
            redactedPaths: $redactedPaths,
            framePrefixes: $framePrefixes,
        );

        $rawValue = PathResolver::get($submittedValues, $path);
        $accepted = $this->resolveAccepted($rawValue, $props);

        return [
            'field' => $path,
            'accepted' => $accepted,
            'wording' => $wording,
            'label' => $rawLabel,
        ];
    }

    /**
     * @param  array<string, mixed>  $authContext
     */
    private function nodeCanBeSeen(NodeContract $node, array $authContext): bool
    {
        return ! method_exists($node, 'canBeSeen') || $node->canBeSeen($authContext) !== false;
    }

    /**
     * @param  array<string, true>  $hiddenLookup
     */
    private function isPathHidden(string $path, array $hiddenLookup): bool
    {
        if ($hiddenLookup === []) {
            return false;
        }

        if (isset($hiddenLookup[$path])) {
            return true;
        }

        $segments = explode('.', $path);
        while (count($segments) > 1) {
            array_pop($segments);
            if (isset($hiddenLookup[implode('.', $segments)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function resolveAccepted(mixed $rawValue, array $props): bool
    {
        $checkedValue = ($props['checkedValue'] ?? null) !== null ? $props['checkedValue'] : true;

        if ($checkedValue === true) {
            if (is_bool($rawValue)) {
                return $rawValue;
            }

            if (is_int($rawValue)) {
                return $rawValue === 1;
            }

            if (is_string($rawValue)) {
                return filter_var($rawValue, FILTER_VALIDATE_BOOLEAN);
            }

            return false;
        }

        return $rawValue === $checkedValue;
    }

    /**
     * @param  array<string, mixed>  $interpolationData
     * @param  list<array<string, mixed>>  $interpolationFrames
     * @return list<array<string, mixed>>
     */
    private function pushInterpolationFrame(
        array $interpolationData,
        array $interpolationFrames,
        string $rowPath,
    ): array {
        if ($interpolationData === []) {
            return [];
        }

        $row = PathResolver::get($interpolationData, $rowPath);
        /** @var array<string, mixed> $normalizedRow */
        $normalizedRow = is_array($row) ? $row : [];

        return [...$interpolationFrames, $normalizedRow];
    }

    private function resolveFieldPath(Checkbox $field, ?string $currentPrefix): string
    {
        if ($currentPrefix !== null && $currentPrefix !== '') {
            return "{$currentPrefix}.".$field->getName();
        }

        $path = $field->getPath();

        return $path !== '' ? $path : $field->getName();
    }

    private function joinPrefix(?string $currentPrefix, ?string $segment): ?string
    {
        if ($segment === null || $segment === '') {
            return $currentPrefix;
        }

        return $currentPrefix !== null && $currentPrefix !== ''
            ? "{$currentPrefix}.{$segment}"
            : $segment;
    }

    private function isRepeater(ContainerContract $container): bool
    {
        if ($container instanceof Repeater) {
            return true;
        }

        if (method_exists($container, 'getComponent')) {
            $component = $container->getComponent();

            return $component === 'repeater' || $component === 'table_repeater';
        }

        return false;
    }

    private function resolveSalt(?string $salt = null): string
    {
        if ($salt !== null && trim($salt) !== '') {
            return $salt;
        }

        if ($this->ipHashSalt !== null && trim($this->ipHashSalt) !== '') {
            return $this->ipHashSalt;
        }

        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $config = $container->make('config');
            $configuredSalt = $config->get('form-builder.compliance.ip_hash_salt');
            if (is_string($configuredSalt) && trim($configuredSalt) !== '') {
                return $configuredSalt;
            }

            $appKey = $config->get('app.key');
            if (is_string($appKey) && trim($appKey) !== '') {
                return $appKey;
            }
        }

        throw new RuntimeException('A non-empty IP hash salt (form-builder.compliance.ip_hash_salt or app.key) is required to hash consent snapshot IP addresses.');
    }

    private function resolveConnection(?string $connectionName = null): ConnectionInterface
    {
        if ($this->db !== null) {
            return $this->db->connection($connectionName);
        }

        $container = IlluminateContainer::getInstance();

        if ($container->bound(ConnectionResolverInterface::class)) {
            return $container->make(ConnectionResolverInterface::class)->connection($connectionName);
        }

        if ($container->bound('db')) {
            return $container->make('db')->connection($connectionName);
        }

        throw new RuntimeException('A database ConnectionResolverInterface is required to record consent snapshots.');
    }
}
