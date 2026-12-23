<?php

declare(strict_types=1);

namespace Eidos\Forms\Branding;

use Closure;
use Eidos\Forms\Contracts\BrandingResolverContract;
use Eidos\Forms\Events\Ux\BrandingContrastAdjusted;
use Eidos\Forms\Events\Ux\BrandingRejected;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Support\DevToolsGate;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

final class BrandingResolver implements BrandingResolverContract
{
    public const string RESOLVER_BINDING = 'form-builder.branding-resolver';

    public function __construct(
        private readonly ?Container $container = null,
    ) {}

    /**
     * Resolve runtime branding configuration for the form and tenant, or null for theme defaults.
     *
     * @return array<string, mixed>|null
     */
    public function resolve(AbstractForm $form, int|string|null $tenantId): ?array
    {
        if ($this->readBoolConfig('form-builder.branding.enabled', true) === false) {
            return null;
        }

        $merged = $this->resolveGlobalBranding();

        $tenantBranding = $this->resolveTenantBranding($form, $tenantId);
        if ($tenantBranding !== null) {
            $merged = $merged !== null ? $merged->merge($tenantBranding) : $tenantBranding;
        }

        $profileBranding = $this->resolveProfileBranding($form);
        if ($profileBranding !== null) {
            $merged = $merged !== null ? $merged->merge($profileBranding) : $profileBranding;
        }

        $formBranding = $this->resolveFormBranding($form->getConfig());
        if ($formBranding !== null) {
            $merged = $merged !== null ? $merged->merge($formBranding) : $formBranding;
        }

        if ($merged === null) {
            return null;
        }

        return $this->enforceAndSerialize($merged, $form->id(), $tenantId);
    }

    /**
     * Enforce contrast rules and produce the serialized `ui.branding` schema payload.
     *
     * @return array{
     *     logo: array{url: string, alt: string, height: int, renderAs: 'img'}|null,
     *     cssVars: array<string, string>,
     *     cssVarsDark: array<string, string>,
     *     fontFamily: string|null,
     *     contrastReport: array{pass: bool, pairs: list<array{fg: string, bg: string, ratio: float, required: float, pass: bool}>}|null,
     * }|null
     */
    public function enforceAndSerialize(FormBranding $branding, string $formKey, int|string|null $tenantId): ?array
    {
        $enforcement = strtolower($this->readStringConfig('form-builder.branding.contrast.enforcement', 'auto_fix'));
        $textMin = $this->readFloatConfig('form-builder.branding.contrast.text_min', 4.5);
        $nonTextMin = $this->readFloatConfig('form-builder.branding.contrast.non_text_min', 3.0);

        $effective = $branding;
        $lightReport = BrandingValidator::check($effective, dark: false, textMin: $textMin, nonTextMin: $nonTextMin);
        $darkReport = BrandingValidator::check($effective, dark: true, textMin: $textMin, nonTextMin: $nonTextMin);

        if (! $lightReport['pass'] || ! $darkReport['pass']) {
            if ($enforcement === 'reject') {
                $failures = array_values(array_filter(
                    [...$lightReport['pairs'], ...$darkReport['pairs']],
                    static fn (array $pair): bool => ! $pair['pass'],
                ));

                $this->dispatchEvent(new BrandingRejected($tenantId, $formKey, $failures));
                $this->logWarning('Form branding rejected due to WCAG contrast failures.', [
                    'form_key' => $formKey,
                    'failure_count' => count($failures),
                ]);

                return null;
            }

            if ($enforcement === 'auto_fix') {
                $adjustedTokens = [];

                if (! $lightReport['pass']) {
                    $lightFixed = BrandingValidator::autoFix($effective, dark: false, textMin: $textMin, nonTextMin: $nonTextMin);
                    $effective = $lightFixed['branding'];
                    $lightReport = $lightFixed['report'];
                    $adjustedTokens = [...$adjustedTokens, ...$lightFixed['adjustedTokens']];
                }

                if (! $darkReport['pass']) {
                    $darkFixed = BrandingValidator::autoFix($effective, dark: true, textMin: $textMin, nonTextMin: $nonTextMin);
                    $effective = $darkFixed['branding'];
                    $darkReport = $darkFixed['report'];
                    $adjustedTokens = [...$adjustedTokens, ...$darkFixed['adjustedTokens']];
                }

                if ($adjustedTokens !== []) {
                    $this->dispatchEvent(new BrandingContrastAdjusted(
                        $tenantId,
                        $formKey,
                        array_values(array_unique($adjustedTokens)),
                    ));
                }
            }
        }

        $includeReport = DevToolsGate::isInspectorEnabled($this->resolveContainer());

        return [
            'logo' => $effective->getLogo()?->toArray(),
            'cssVars' => $effective->toCssVars(),
            'cssVarsDark' => $effective->toDarkCssVars(),
            'fontFamily' => $effective->getFontFamily(),
            'contrastReport' => $includeReport ? $lightReport : null,
        ];
    }

    private function resolveGlobalBranding(): ?FormBranding
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return null;
        }

        $raw = $container->make('config')->get('form-builder.branding.defaults');
        if ($raw instanceof FormBranding) {
            return $raw;
        }

        if (is_array($raw) && $raw !== []) {
            /** @var array<string, mixed> $raw */
            try {
                return FormBranding::fromArray($raw);
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function resolveTenantBranding(AbstractForm $form, int|string|null $tenantId): ?FormBranding
    {
        $container = $this->resolveContainer();
        if (! $container->bound(self::RESOLVER_BINDING)) {
            return null;
        }

        try {
            $callback = $container->make(self::RESOLVER_BINDING);
            if (! $callback instanceof Closure) {
                return null;
            }

            $result = $callback($tenantId, $form);
            if ($result instanceof FormBranding) {
                return $result;
            }

            if (is_array($result) && $result !== []) {
                /** @var array<string, mixed> $result */
                return FormBranding::fromArray($result);
            }
        } catch (Throwable $exception) {
            $this->logWarning('Tenant branding resolver failed; falling back to form or base branding.', [
                'form_key' => $form->id(),
                'exception' => $exception::class,
            ]);
        }

        return null;
    }

    private function resolveProfileBranding(AbstractForm $form): ?FormBranding
    {
        $profile = $form->profile();
        if ($profile === null) {
            return null;
        }

        return $this->extractBrandingFromObject($profile);
    }

    private function resolveFormBranding(object $config): ?FormBranding
    {
        return $this->extractBrandingFromObject($config);
    }

    private function extractBrandingFromObject(object $target): ?FormBranding
    {
        if (! method_exists($target, 'getBranding')) {
            return null;
        }

        $raw = $target->getBranding();
        if ($raw instanceof FormBranding) {
            return $raw;
        }

        if (is_array($raw) && $raw !== []) {
            /** @var array<string, mixed> $raw */
            return FormBranding::fromArray($raw);
        }

        return null;
    }

    private function dispatchEvent(object $event): void
    {
        if ($this->resolveContainer()->bound('events')) {
            Event::dispatch($event);
        }
    }

    /**
     * @param  array<string, int|string|null>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        if ($this->resolveContainer()->bound('log')) {
            Log::warning($message, $context);
        }
    }

    private function readBoolConfig(string $key, bool $default): bool
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    private function readStringConfig(string $key, string $default): string
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private function readFloatConfig(string $key, float $default): float
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return (is_int($value) || is_float($value)) && is_finite((float) $value) && (float) $value > 0.0
            ? (float) $value
            : $default;
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
