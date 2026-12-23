<?php

declare(strict_types=1);

namespace Eidos\Forms\Embed;

use Closure;
use Eidos\Forms\Contracts\EmbedPolicyContract;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Support\DevToolsGate;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Throwable;

final class EmbedPolicy implements EmbedPolicyContract
{
    public const string ORIGINS_RESOLVER_BINDING = 'form-builder.embed-origins-resolver';

    public function __construct(
        private readonly ?Container $container = null,
    ) {}

    /**
     * Return validated origin patterns permitted to embed the form for the given tenant.
     *
     * @return list<string>
     */
    public function allowedOrigins(AbstractForm $form, int|string|null $tenantId): array
    {
        if (! $this->isGloballyEnabled() || ! $this->isFormEmbeddable($form)) {
            return [];
        }

        $allowHttp = $this->allowsHttpOrigins();
        $formEmbed = $this->readFormEmbedConfig($form->getConfig());
        $replaceOrigins = ($formEmbed['replaceOrigins'] ?? false) === true;

        $raw = [];
        if (! $replaceOrigins) {
            $raw = [...$raw, ...$this->readGlobalOrigins()];
            $raw = [...$raw, ...$this->resolveTenantOrigins($tenantId)];
        }

        if (isset($formEmbed['allowedOrigins']) && is_array($formEmbed['allowedOrigins'])) {
            foreach ($formEmbed['allowedOrigins'] as $entry) {
                if (is_string($entry)) {
                    $raw[] = $entry;
                }
            }
        }

        $validated = [];
        foreach ($raw as $entry) {
            $normalized = OriginValidator::normalizePattern($entry, $allowHttp);
            if ($normalized !== null) {
                $validated[] = $normalized;
            }
        }

        return array_values(array_unique($validated));
    }

    public function allows(AbstractForm $form, string $origin, int|string|null $tenantId): bool
    {
        if (! $this->isGloballyEnabled() || ! $this->isFormEmbeddable($form)) {
            return false;
        }

        $allowHttp = $this->allowsHttpOrigins();
        $patterns = $this->allowedOrigins($form, $tenantId);
        if ($patterns === []) {
            return false;
        }

        return OriginValidator::isAllowed($origin, $patterns, $allowHttp);
    }

    public function isGloballyEnabled(): bool
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return false;
        }

        return $container->make('config')->get('form-builder.embed.enabled', false) === true;
    }

    public function isFormEmbeddable(AbstractForm $form): bool
    {
        return $this->isConfigEmbeddable($form->getConfig());
    }

    private function isConfigEmbeddable(object $config): bool
    {
        if (! method_exists($config, 'isEmbeddable')) {
            return false;
        }

        return $config->isEmbeddable() === true;
    }

    public function allowsMode(AbstractForm $form, EmbedMode $mode): bool
    {
        $embedConfig = $this->readFormEmbedConfig($form->getConfig());
        $modes = $embedConfig['modes'] ?? null;
        if (! is_array($modes) || $modes === []) {
            return false;
        }

        foreach ($modes as $entry) {
            if ($entry instanceof EmbedMode && $entry === $mode) {
                return true;
            }

            if (is_string($entry) && strtolower(trim($entry)) === $mode->value) {
                return true;
            }
        }

        return false;
    }

    public function allowsHttpOrigins(): bool
    {
        return strtolower(DevToolsGate::currentEnvironment($this->resolveContainer())) === 'local';
    }

    /**
     * @return array<string, mixed>
     */
    public function readFormEmbedConfig(object $config): array
    {
        if (! method_exists($config, 'getEmbedConfig')) {
            return [];
        }

        $raw = $config->getEmbedConfig();

        return is_array($raw) ? $raw : [];
    }

    /**
     * @return list<string>
     */
    private function readGlobalOrigins(): array
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return [];
        }

        $raw = $container->make('config')->get('form-builder.embed.allowed_origins', []);
        if (! is_array($raw)) {
            return [];
        }

        $origins = [];
        foreach ($raw as $entry) {
            if (is_string($entry)) {
                $origins[] = $entry;
            }
        }

        return $origins;
    }

    /**
     * @return list<string>
     */
    private function resolveTenantOrigins(int|string|null $tenantId): array
    {
        $container = $this->resolveContainer();
        if (! $container->bound(self::ORIGINS_RESOLVER_BINDING)) {
            return [];
        }

        try {
            $callback = $container->make(self::ORIGINS_RESOLVER_BINDING);
            if (! $callback instanceof Closure) {
                return [];
            }

            $raw = $callback($tenantId);
            if (! is_array($raw)) {
                return [];
            }

            $origins = [];
            foreach ($raw as $entry) {
                if (is_string($entry)) {
                    $origins[] = $entry;
                }
            }

            return $origins;
        } catch (Throwable) {
            return [];
        }
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
