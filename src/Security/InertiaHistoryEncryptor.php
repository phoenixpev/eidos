<?php

declare(strict_types=1);

namespace Eidos\Forms\Security;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\PrivacyManager;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class InertiaHistoryEncryptor
{
    /** @var list<string> */
    private const EXCLUDED_ROUTE_PATTERNS = [
        'form-builder.schema',
        'form-builder.options',
        'form-builder.lookup',
        'form-builder.validate',
        'form-builder.pdf',
        'form-builder.telemetry',
        'form-builder.drafts',
        'form-builder.drafts.*',
        'form-builder.autosave',
        'form-builder.autosave.*',
        'form-builder.uploads',
        'form-builder.uploads.*',
        'form-builder.templates',
        'form-builder.templates.*',
        'form-builder.revisions',
        'form-builder.revisions.*',
        'form-builder.submissions.*',
        'form-builder.reviews',
        'form-builder.reviews.*',
        'form-builder.partial',
        'form-builder.partial.*',
        'form-builder.dev.*',
        'form-builder.mcp',
        'form-builder.mcp.*',
    ];

    public function __construct(
        private readonly ?Container $container = null,
    ) {}

    /**
     * Trigger Inertia v2 history encryption when enabled, sensitive nodes are present,
     * and the current request is a real Inertia/HTML web page request.
     */
    public function encryptIfSensitive(bool $hasSensitiveNodes, ?Request $request = null): bool
    {
        if (! $hasSensitiveNodes) {
            return false;
        }

        if ($this->readConfig('form-builder.security.auto_encrypt_inertia_history', true) !== true) {
            return false;
        }

        $resolvedRequest = $request ?? $this->resolveCurrentRequest();
        if ($resolvedRequest === null || ! $this->isEligibleRequest($resolvedRequest)) {
            return false;
        }

        return $this->invokeEncryptHistory();
    }

    /**
     * Inspect visible/authorized nodes and trigger Inertia v2 history encryption when any are sensitive.
     *
     * @param  array<array-key, NodeContract>  $nodes
     * @param  array<string, mixed>  $context
     */
    public function encryptForNodes(array $nodes, ?Request $request = null, array $context = []): bool
    {
        return $this->encryptIfSensitive($this->hasSensitiveNodes($nodes, $context), $request);
    }

    /**
     * Determine whether any authorized node in the tree is sensitive, encrypted, or redacted.
     *
     * @param  array<array-key, NodeContract>  $nodes
     * @param  array<string, mixed>  $context
     */
    public function hasSensitiveNodes(array $nodes, array $context = []): bool
    {
        return $this->nodesContainSensitive($nodes, $context, $this->resolveDefaultsResolver(), []);
    }

    /**
     * @param  array<array-key, NodeContract>  $nodes
     * @param  array<string, mixed>  $context
     * @param  list<PiiCategoryContract>  $inheritedCategories
     */
    private function nodesContainSensitive(
        array $nodes,
        array $context,
        PrivacyDefaultsResolver $resolver,
        array $inheritedCategories,
    ): bool {
        foreach ($nodes as $node) {
            if (method_exists($node, 'canBeSeen') && $node->canBeSeen($context) === false) {
                continue;
            }

            $nextInherited = $inheritedCategories;
            if ($node instanceof AbstractContainer) {
                if ($node->isNotPii()) {
                    $nextInherited = [];
                } elseif ($node->getPiiCategories() !== []) {
                    $nextInherited = $node->getPiiCategories();
                }
            }

            if ($node instanceof FieldContract) {
                $resolved = $resolver->resolve($node, [], $inheritedCategories);
                if ($resolved['sensitive'] || $resolved['encrypted'] || $resolved['redacted']) {
                    return true;
                }
            }

            if ($node instanceof BlockBuilder) {
                foreach ($node->getBlocks() as $block) {
                    if (! $block->canBeSeen($context)) {
                        continue;
                    }

                    if ($this->nodesContainSensitive($block->getSchema(), $context, $resolver, $nextInherited)) {
                        return true;
                    }
                }
            }

            if ($node instanceof Repeater && $this->nodesContainSensitive($node->getPivotSchema(), $context, $resolver, $nextInherited)) {
                return true;
            }

            if ($node instanceof MatrixField && $node->getExpandableDetailSchema() !== []) {
                $detailInherited = $node->isNotPii()
                    ? []
                    : ($node->getPiiCategories() !== [] ? $node->getPiiCategories() : $inheritedCategories);
                if ($this->nodesContainSensitive($node->getExpandableDetailSchema(), $context, $resolver, $detailInherited)) {
                    return true;
                }
            }

            if ($node instanceof ContainerContract && $this->nodesContainSensitive($node->getChildren(), $context, $resolver, $nextInherited)) {
                return true;
            }
        }

        return false;
    }

    private function resolveDefaultsResolver(): PrivacyDefaultsResolver
    {
        $container = $this->container ?? IlluminateContainer::getInstance();
        if ($container->bound(PrivacyManager::class)) {
            return $container->make(PrivacyManager::class)->defaultsResolver();
        }

        if ($container->bound(PrivacyDefaultsResolver::class)) {
            return $container->make(PrivacyDefaultsResolver::class);
        }

        return new PrivacyDefaultsResolver($container);
    }

    private function isEligibleRequest(Request $request): bool
    {
        $inertiaHeader = $request->header('X-Inertia');
        $isInertia = is_string($inertiaHeader)
            && trim($inertiaHeader) !== ''
            && ! in_array(strtolower(trim($inertiaHeader)), ['false', '0'], true);

        $container = $this->container ?? IlluminateContainer::getInstance();
        if ($container instanceof Application && $container->runningInConsole()) {
            $isRoutedTestRequest = $container->runningUnitTests()
                && ($request->route() !== null || $isInertia);

            if (! $isRoutedTestRequest) {
                return false;
            }
        }

        if ($request->routeIs(...self::EXCLUDED_ROUTE_PATTERNS)) {
            return false;
        }

        if ($request->is(...$this->excludedPathPatterns())) {
            return false;
        }

        if ($request->expectsJson() && ! $isInertia) {
            return false;
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function excludedPathPatterns(): array
    {
        $rawPrefix = $this->readConfig('form-builder.route_prefix', '_form-builder');
        $prefix = is_string($rawPrefix) && trim($rawPrefix, '/') !== ''
            ? trim($rawPrefix, '/')
            : '_form-builder';

        return [
            'api',
            'api/*',
            "{$prefix}/*/schema",
            "{$prefix}/*/fields/*/options",
            "{$prefix}/*/fields/*/lookup",
            "{$prefix}/*/validate",
            "{$prefix}/*/pdf",
            "{$prefix}/*/telemetry",
            "{$prefix}/*/drafts",
            "{$prefix}/*/drafts/*",
            "{$prefix}/*/autosave",
            "{$prefix}/*/autosave/*",
            "{$prefix}/*/uploads",
            "{$prefix}/*/uploads/*",
            "{$prefix}/*/templates",
            "{$prefix}/*/templates/*",
            "{$prefix}/*/revisions",
            "{$prefix}/*/revisions/*",
            "{$prefix}/*/submissions/*",
            "{$prefix}/*/reviews",
            "{$prefix}/*/reviews/*",
            "{$prefix}/*/partial",
            "{$prefix}/*/partial/*",
            "{$prefix}/*/dev/*",
            "{$prefix}/mcp",
            "{$prefix}/mcp/*",
        ];
    }

    private function invokeEncryptHistory(): bool
    {
        if (! class_exists(Inertia::class)) {
            return false;
        }

        try {
            $root = Inertia::getFacadeRoot();
        } catch (\Throwable) {
            return false;
        }

        if (! is_object($root)) {
            return false;
        }

        if (! method_exists($root, 'encryptHistory')) {
            return false;
        }

        Inertia::encryptHistory();

        return true;
    }

    private function resolveCurrentRequest(): ?Request
    {
        $container = $this->container ?? IlluminateContainer::getInstance();
        if (! $container->bound('request')) {
            return null;
        }

        return $container->make('request');
    }

    private function readConfig(string $key, mixed $default): mixed
    {
        $container = $this->container ?? IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        return $container->make('config')->get($key, $default);
    }
}
