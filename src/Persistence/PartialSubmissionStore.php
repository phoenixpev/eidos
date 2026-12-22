<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Forms\Config\PartialCaptureConfig;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

final class PartialSubmissionStore
{
    public const int MAX_PAYLOAD_BYTES = 262_144;

    private const int MAX_DEPTH = 16;

    private const int PRUNE_BATCH_SIZE = 500;

    private const int MAX_STEP_LENGTH = 120;

    /** @var array<string, true> */
    private const array FORBIDDEN_KEYS = [
        '_token' => true,
        '_method' => true,
        '_action' => true,
        '_fb_hp_website' => true,
        '_fb_hp_token' => true,
        '_spam_token' => true,
        'cf-turnstile-response' => true,
        'h-captcha-response' => true,
        'g-recaptcha-response' => true,
        'contextToken' => true,
        '_contextToken' => true,
        'acknowledged_warnings' => true,
        '__proto__' => true,
        'constructor' => true,
        'prototype' => true,
    ];

    private readonly string $table;

    public function __construct(
        private readonly ?ConnectionResolverInterface $db = null,
        string $table = 'form_partial_submissions',
    ) {
        $trimmed = trim($table);
        $this->table = $trimmed !== '' ? $trimmed : 'form_partial_submissions';
    }

    public function tableName(): string
    {
        return $this->table;
    }

    public function hasTable(): bool
    {
        $connection = $this->connection();

        return $connection instanceof Connection
            && $connection->getSchemaBuilder()->hasTable($this->table);
    }

    /**
     * Strictly filter values to `$config->fields`, strip passwords/autosave-excluded/internal keys,
     * strip forged encryption markers, and encrypt values for fields marked `encrypted()`.
     *
     * @param  array<string, mixed>  $values
     * @param  list<NodeContract>  $nodes
     * @return array<string, mixed>
     */
    public function sanitizeAndFilterPayload(
        array $values,
        PartialCaptureConfig $config,
        array $nodes,
        ?string $scopeHash = null,
    ): array {
        if ($config->fields === [] || $values === []) {
            return [];
        }

        $encodedRaw = json_encode($values, JSON_THROW_ON_ERROR);
        if (strlen($encodedRaw) > self::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException('Partial submission payload exceeds maximum allowed size.');
        }

        $excludedPaths = [];
        $encryptedPaths = [];
        self::walkNodeSecurity($nodes, null, $excludedPaths, $encryptedPaths);

        $excludedPaths = array_values(array_unique($excludedPaths));
        $encryptedPaths = array_values(array_unique($encryptedPaths));

        $filtered = self::pickAllowlisted($values, $config->fields, $excludedPaths);
        if ($filtered === []) {
            return [];
        }

        if ($excludedPaths !== []) {
            $filtered = PathResolver::forgetAtPaths($filtered, $excludedPaths);
        }

        $withoutInternal = self::stripInternalKeys($filtered);
        $stripped = FieldEncryption::stripMarkers($withoutInternal);

        /** @var array<string, mixed> $clean */
        $clean = [];
        if (is_array($stripped)) {
            foreach ($stripped as $key => $value) {
                if (is_string($key)) {
                    $clean[$key] = $value;
                }
            }
        }

        if ($clean === [] || $encryptedPaths === []) {
            return $clean;
        }

        $context = $scopeHash !== null && $scopeHash !== ''
            ? FieldEncryption::scopeContext($scopeHash)
            : null;

        return FieldEncryption::encryptPayload($clean, $encryptedPaths, $context);
    }

    /**
     * Filter, strip, encrypt, and upsert an active partial funnel capture row.
     *
     * @param  array<string, mixed>  $values
     * @param  list<NodeContract>  $nodes
     */
    public function upsert(
        string $formKey,
        string $ownerKey,
        array $values,
        PartialCaptureConfig $config,
        array $nodes,
        int $formVersion = 1,
        ?string $lastStep = null,
        int|string|null $tenantId = null,
        ?string $sessionHash = null,
    ): string {
        if (trim($formKey) === '') {
            throw new InvalidArgumentException('Partial submission formKey cannot be empty.');
        }

        if (trim($ownerKey) === '') {
            throw new InvalidArgumentException('Partial submission ownerKey cannot be empty.');
        }

        $normalizedTenantId = TenantContext::normalize($tenantId);
        $scopeHash = ScopeHash::make($normalizedTenantId, $formKey, $ownerKey, null);
        $payload = $this->sanitizeAndFilterPayload($values, $config, $nodes, $scopeHash);
        $encodedPayload = json_encode($payload === [] ? new stdClass : $payload, JSON_THROW_ON_ERROR);
        if (strlen($encodedPayload) > self::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException('Partial submission payload exceeds maximum allowed size.');
        }

        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->addDays($config->ttlDays);
        $normalizedStep = $lastStep !== null && trim($lastStep) !== ''
            ? mb_substr(trim($lastStep), 0, self::MAX_STEP_LENGTH)
            : null;
        $normalizedSessionHash = $sessionHash !== null && trim($sessionHash) !== ''
            ? trim($sessionHash)
            : null;

        $this->connection()->table($this->table)->upsert(
            [[
                'id' => Str::orderedUuid()->toString(),
                'scope_hash' => $scopeHash,
                'tenant_id' => $normalizedTenantId,
                'form_key' => $formKey,
                'form_version' => max(1, $formVersion),
                'owner_key' => $ownerKey,
                'session_hash' => $normalizedSessionHash,
                'last_step' => $normalizedStep,
                'payload' => $encodedPayload,
                'completed_at' => null,
                'expires_at' => $expiresAt->toDateTimeString(),
                'created_at' => $now->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]],
            ['scope_hash'],
            ['form_version', 'session_hash', 'last_step', 'payload', 'completed_at', 'expires_at', 'updated_at'],
        );

        return $scopeHash;
    }

    /**
     * Mark an active partial capture row as completed for the given form/owner/tenant scope.
     */
    public function markCompleted(string $formKey, string $ownerKey, int|string|null $tenantId = null): int
    {
        $normalizedTenantId = TenantContext::normalize($tenantId);
        $scopeHash = ScopeHash::make($normalizedTenantId, $formKey, $ownerKey, null);
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        return $this->connection()->table($this->table)
            ->where('scope_hash', $scopeHash)
            ->whereNull('completed_at')
            ->update([
                'completed_at' => $now,
                'updated_at' => $now,
            ]);
    }

    /**
     * Delete expired partial capture rows in bounded batches.
     */
    public function pruneExpired(?int $maxBatches = null): int
    {
        if ($maxBatches !== null && $maxBatches <= 0) {
            return 0;
        }

        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $connection = $this->connection();
        $deletedTotal = 0;
        $batches = 0;

        while ($maxBatches === null || $batches < $maxBatches) {
            /** @var list<int|string> $ids */
            $ids = [];
            $plucked = $connection->table($this->table)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $now)
                ->orderBy('expires_at')
                ->limit(self::PRUNE_BATCH_SIZE)
                ->pluck('id');

            foreach ($plucked as $id) {
                if (is_int($id) || (is_string($id) && $id !== '')) {
                    $ids[] = $id;
                }
            }

            if ($ids === []) {
                break;
            }

            $deletedTotal += $connection->table($this->table)
                ->whereIn('id', $ids)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $now)
                ->delete();

            $batches++;

            if (count($ids) < self::PRUNE_BATCH_SIZE) {
                break;
            }
        }

        return $deletedTotal;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $allowedFields
     * @param  list<string>  $excludedPaths
     * @return array<string, mixed>
     */
    private static function pickAllowlisted(array $values, array $allowedFields, array $excludedPaths): array
    {
        /** @var array<string, mixed> $filtered */
        $filtered = [];

        foreach ($allowedFields as $rawPath) {
            $path = trim($rawPath);
            if ($path === '' || self::hasInvalidOrForbiddenSegment($path) || self::pathIsExcluded($path, $excludedPaths)) {
                continue;
            }

            if (! str_contains($path, '*') && array_key_exists($path, $values)) {
                PathResolver::set($filtered, $path, $values[$path]);

                continue;
            }

            /** @var array<int|string, mixed> $target */
            $target = $filtered;
            self::pickSegments($values, explode('.', $path), $target);

            /** @var array<string, mixed> $normalizedTarget */
            $normalizedTarget = [];
            foreach ($target as $key => $value) {
                if (is_string($key)) {
                    $normalizedTarget[$key] = $value;
                }
            }

            $filtered = $normalizedTarget;
        }

        return $filtered;
    }

    /**
     * @param  array<int|string, mixed>  $source
     * @param  list<string>  $segments
     * @param  array<int|string, mixed>  $target
     */
    private static function pickSegments(array $source, array $segments, array &$target, int $depth = 0): void
    {
        if ($depth >= self::MAX_DEPTH) {
            return;
        }

        $segment = array_shift($segments);
        if ($segment === null) {
            return;
        }

        if ($segment === '*') {
            foreach ($source as $key => $value) {
                if (is_string($key) && isset(self::FORBIDDEN_KEYS[$key])) {
                    continue;
                }

                if ($segments === []) {
                    $target[$key] = $value;
                } elseif (is_array($value)) {
                    $existing = isset($target[$key]) && is_array($target[$key]) ? $target[$key] : [];
                    $before = $existing;
                    self::pickSegments($value, $segments, $existing, $depth + 1);
                    if ($existing !== $before) {
                        $target[$key] = $existing;
                    }
                }
            }

            return;
        }

        if (isset(self::FORBIDDEN_KEYS[$segment])) {
            return;
        }

        $matchedKey = null;
        if (array_key_exists($segment, $source)) {
            $matchedKey = $segment;
        } elseif (ctype_digit($segment) && array_key_exists((int) $segment, $source)) {
            $matchedKey = (int) $segment;
        }

        if ($matchedKey === null) {
            return;
        }

        if ($segments === []) {
            $target[$matchedKey] = $source[$matchedKey];
        } elseif (is_array($source[$matchedKey])) {
            $existing = isset($target[$matchedKey]) && is_array($target[$matchedKey]) ? $target[$matchedKey] : [];
            $before = $existing;
            self::pickSegments($source[$matchedKey], $segments, $existing, $depth + 1);
            if ($existing !== $before) {
                $target[$matchedKey] = $existing;
            }
        }
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @return array<int|string, mixed>
     */
    private static function stripInternalKeys(array $data, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [];
        }

        $wasList = array_is_list($data);
        $cleaned = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && isset(self::FORBIDDEN_KEYS[$key])) {
                continue;
            }

            $cleaned[$key] = is_array($value) ? self::stripInternalKeys($value, $depth + 1) : $value;
        }

        return $wasList ? array_values($cleaned) : $cleaned;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  list<string>  $excludedPaths
     * @param  list<string>  $encryptedPaths
     * @param  list<PiiCategoryContract>  $inheritedCategories
     */
    private static function walkNodeSecurity(
        array $nodes,
        ?string $prefix,
        array &$excludedPaths,
        array &$encryptedPaths,
        ?PrivacyDefaultsResolver $resolver = null,
        array $inheritedCategories = [],
    ): void {
        $defaultsResolver = $resolver ?? self::resolvePrivacyDefaultsResolver();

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
                $nodePath = self::joinPath($prefix, $node->getName());
                if ($nodePath === '') {
                    continue;
                }

                if (self::isExcludedNode($node, $defaultsResolver, $inheritedCategories)) {
                    $excludedPaths[] = $nodePath;

                    continue;
                }

                $nextPrefix = $nodePath.'.*.'.$node->getDataKey();
                foreach ($node->getBlocks() as $block) {
                    self::walkNodeSecurity(
                        $block->getSchema(),
                        $nextPrefix,
                        $excludedPaths,
                        $encryptedPaths,
                        $defaultsResolver,
                        $nextInherited,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $nodePath = self::joinPath($prefix, $node->getName());
                if ($nodePath === '') {
                    continue;
                }

                if (self::isExcludedNode($node, $defaultsResolver, $inheritedCategories)) {
                    $excludedPaths[] = $nodePath;

                    continue;
                }

                $nextPrefix = $nodePath.'.*';
                self::walkNodeSecurity(
                    [...$node->getChildren(), ...$node->getPivotSchema()],
                    $nextPrefix,
                    $excludedPaths,
                    $encryptedPaths,
                    $defaultsResolver,
                    $nextInherited,
                );

                continue;
            }

            if ($node instanceof MatrixField) {
                $nodePath = self::joinPath($prefix, $node->getName());
                if ($nodePath !== '') {
                    if (self::isExcludedNode($node, $defaultsResolver, $inheritedCategories)) {
                        $excludedPaths[] = $nodePath;
                    }

                    if (self::isEncryptedNode($node, $defaultsResolver, $inheritedCategories)) {
                        $encryptedPaths[] = $nodePath;
                    }

                    if ($node->getExpandableDetailSchema() !== []) {
                        $detailInherited = $node->isNotPii()
                            ? []
                            : ($node->getPiiCategories() !== [] ? $node->getPiiCategories() : $inheritedCategories);
                        self::walkNodeSecurity(
                            $node->getExpandableDetailSchema(),
                            $nodePath.'.*',
                            $excludedPaths,
                            $encryptedPaths,
                            $defaultsResolver,
                            $detailInherited,
                        );
                    }
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? self::joinPath($prefix, $groupPrefix)
                    : $prefix;

                if ($groupPrefix !== null && $groupPrefix !== '' && self::isExcludedNode($node, $defaultsResolver, $inheritedCategories)) {
                    $excludedPaths[] = $nextPrefix;

                    continue;
                }

                self::walkNodeSecurity(
                    $node->getChildren(),
                    $nextPrefix,
                    $excludedPaths,
                    $encryptedPaths,
                    $defaultsResolver,
                    $nextInherited,
                );

                continue;
            }

            $nodePath = self::joinPath($prefix, $node->getName());
            if ($nodePath === '') {
                continue;
            }

            if (self::isExcludedNode($node, $defaultsResolver, $inheritedCategories)) {
                $excludedPaths[] = $nodePath;
            }

            if (self::isEncryptedNode($node, $defaultsResolver, $inheritedCategories)) {
                $encryptedPaths[] = $nodePath;
            }
        }
    }

    /**
     * @param  list<PiiCategoryContract>  $inheritedCategories
     */
    private static function isExcludedNode(
        NodeContract $node,
        PrivacyDefaultsResolver $defaultsResolver,
        array $inheritedCategories = [],
    ): bool {
        if ($node instanceof PasswordInput) {
            return true;
        }

        if ($node instanceof FieldContract) {
            $resolved = $defaultsResolver->resolve($node, [], $inheritedCategories);
            if (
                $resolved['excludeFromAutosave']
                || $resolved['excludeFromPartialCapture']
                || $resolved['sensitive']
                || $resolved['redacted']
            ) {
                return true;
            }

            return method_exists($node, 'shouldExcludeFromAutosave') && (bool) $node->shouldExcludeFromAutosave();
        }

        if (method_exists($node, 'isExcludedFromAutosave') && (bool) $node->isExcludedFromAutosave()) {
            return true;
        }

        if (method_exists($node, 'shouldExcludeFromAutosave') && (bool) $node->shouldExcludeFromAutosave()) {
            return true;
        }

        if (! $node instanceof ContainerContract) {
            $serialized = $node->toArray();
            if (($serialized['excludeFromAutosave'] ?? false) === true) {
                return true;
            }

            $props = $serialized['props'] ?? null;
            if (is_array($props) && ($props['excludeFromAutosave'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<PiiCategoryContract>  $inheritedCategories
     */
    private static function isEncryptedNode(
        NodeContract $node,
        PrivacyDefaultsResolver $defaultsResolver,
        array $inheritedCategories = [],
    ): bool {
        if ($node instanceof FieldContract) {
            return $defaultsResolver->resolve($node, [], $inheritedCategories)['encrypted'];
        }

        return method_exists($node, 'isEncrypted') && (bool) $node->isEncrypted();
    }

    private static function resolvePrivacyDefaultsResolver(): PrivacyDefaultsResolver
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound(PrivacyManager::class)) {
            return $container->make(PrivacyManager::class)->defaultsResolver();
        }

        if ($container->bound(PrivacyDefaultsResolver::class)) {
            return $container->make(PrivacyDefaultsResolver::class);
        }

        return new PrivacyDefaultsResolver($container);
    }

    private static function hasInvalidOrForbiddenSegment(string $path): bool
    {
        $segments = explode('.', $path);
        if ($segments[0] === '' || $segments[0] === '*') {
            return true;
        }

        foreach ($segments as $segment) {
            if ($segment === '' || isset(self::FORBIDDEN_KEYS[$segment])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $excludedPaths
     */
    private static function pathIsExcluded(string $path, array $excludedPaths): bool
    {
        if ($excludedPaths === []) {
            return false;
        }

        $segments = explode('.', $path);
        $segmentCount = count($segments);

        foreach ($excludedPaths as $excluded) {
            if ($excluded === $path) {
                return true;
            }

            $pattern = explode('.', $excluded);
            if (count($pattern) > $segmentCount) {
                continue;
            }

            $matched = true;
            foreach ($pattern as $index => $patternSegment) {
                if ($patternSegment !== '*' && $patternSegment !== $segments[$index]) {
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

    private static function joinPath(?string $prefix, string $segment): string
    {
        if ($prefix === null || $prefix === '') {
            return $segment;
        }

        if ($segment === '') {
            return $prefix;
        }

        return "{$prefix}.{$segment}";
    }

    private function connection(): ConnectionInterface
    {
        return $this->db !== null
            ? $this->db->connection()
            : DB::connection();
    }
}
