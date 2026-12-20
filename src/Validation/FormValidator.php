<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation;

use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\Sanitizer;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;

final class FormValidator
{
    public function __construct(
        private readonly RuleCompiler $compiler = new RuleCompiler(),
        private readonly Sanitizer $sanitizer = new Sanitizer(),
        private readonly HiddenStateCleaner $cleaner = new HiddenStateCleaner(),
        private readonly ?ValidatorFactory $validatorFactory = null,
        private readonly ?Container $container = null,
    ) {}

    /**
     * Clean, sanitize, and validate form state, optionally scoped to Precognition-Validate-Only keys.
     *
     * @param list<NodeContract> $nodes
     * @param array<string, mixed> $data
     * @param array<string, string> $formMessages
     * @param array<string, mixed> $originalState
     * @param array<string, mixed> $context
     * @param list<string>|null $onlyKeys Field or container paths (null validates all).
     * @return array{data: array<string, mixed>, errors: array<string, list<string>>, valid: bool}
     */
    public function validate(
        array $nodes,
        array $data,
        string $formId,
        array $formMessages = [],
        array $originalState = [],
        array $context = [],
        ?array $onlyKeys = null,
        bool $bailByDefault = false,
        ?OptionContext $optionContext = null,
        bool $isSubmit = true,
    ): array {
        $cleaned = $this->cleaner->clean(
            nodes: $nodes,
            state: $data,
            originalState: $originalState,
            context: $context,
            isSubmit: $isSubmit,
        );

        $compiled = $this->compiler->compile(
            nodes: $nodes,
            state: $cleaned,
            formId: $formId,
            formMessages: $formMessages,
            context: $context,
            bailByDefault: $bailByDefault,
        );

        $sanitized = $this->sanitizer->sanitizePayload($cleaned, $compiled['sanitizers']);

        $validator = $this->resolveValidatorFactory()->make(
            $sanitized,
            $compiled['rules'],
            $compiled['messages'],
            $compiled['attributes'],
        );

        /** @var array<string, list<string>> $errors */
        $errors = [];
        foreach ($validator->errors()->messages() as $key => $messages) {
            if ($this->matchesOnlyKeys($key, $onlyKeys)) {
                $errors[$key] = array_values(array_map('strval', $messages));
            }
        }

        $this->validateRemoteOptions(
            remoteProviders: $compiled['remoteProviders'],
            sanitized: $sanitized,
            formId: $formId,
            onlyKeys: $onlyKeys,
            baseContext: $optionContext,
            errors: $errors,
        );

        return [
            'data' => $sanitized,
            'errors' => $errors,
            'valid' => $errors === [],
        ];
    }

    /**
     * @param array<string, OptionProviderContract|class-string<OptionProviderContract>> $remoteProviders
     * @param array<string, mixed> $sanitized
     * @param list<string>|null $onlyKeys
     * @param array<string, list<string>> $errors
     */
    private function validateRemoteOptions(
        array $remoteProviders,
        array $sanitized,
        string $formId,
        ?array $onlyKeys,
        ?OptionContext $baseContext,
        array &$errors,
    ): void {
        if ($remoteProviders === []) {
            return;
        }

        $container = $this->resolveContainer();

        foreach ($remoteProviders as $path => $providerOrClass) {
            if (! $this->matchesOnlyKeys($path, $onlyKeys)) {
                continue;
            }

            if (isset($errors[$path]) && $errors[$path] !== []) {
                continue;
            }

            $rawValue = PathResolver::get($sanitized, $path);
            $values = $this->normalizeOptionValues($rawValue);
            if ($values === []) {
                continue;
            }

            $provider = $providerOrClass instanceof OptionProviderContract
                ? $providerOrClass
                : $container->make($providerOrClass);

            if (! $provider instanceof OptionProviderContract) {
                throw new \InvalidArgumentException("Option provider for [{$path}] must implement OptionProviderContract.");
            }

            $providerContext = new OptionContext(
                formId: $baseContext?->formId ?? $formId,
                fieldPath: $path,
                ownerKey: $baseContext?->ownerKey,
                subjectId: $baseContext?->subjectId,
                dependencies: $sanitized,
                tenantId: $baseContext?->tenantId,
                user: $baseContext?->user,
                meta: $baseContext?->meta ?? [],
            );

            if (! $provider->validateValues($values, $providerContext)) {
                $errors[$path][] = $this->invalidOptionMessage();
            }
        }
    }

    /**
     * @return list<string|int>
     */
    private function normalizeOptionValues(mixed $rawValue): array
    {
        if ($rawValue === null || $rawValue === '') {
            return [];
        }

        if (is_int($rawValue) || is_string($rawValue)) {
            return [$rawValue];
        }

        if (! is_array($rawValue)) {
            return [];
        }

        $normalized = [];
        foreach ($rawValue as $item) {
            if (is_int($item) || is_string($item)) {
                if ($item !== '') {
                    $normalized[] = $item;
                }
            }
        }

        return $normalized;
    }

    /**
     * Match exact keys as well as descendants (e.g. `items` retains `items.0.qty` errors).
     *
     * @param list<string>|null $onlyKeys
     */
    private function matchesOnlyKeys(string $errorKey, ?array $onlyKeys): bool
    {
        if ($onlyKeys === null) {
            return true;
        }

        foreach ($onlyKeys as $allowed) {
            $trimmed = trim($allowed);
            if ($trimmed === '') {
                continue;
            }

            if ($errorKey === $trimmed || str_starts_with($errorKey, "{$trimmed}.")) {
                return true;
            }
        }

        return false;
    }

    private function invalidOptionMessage(): string
    {
        $container = $this->resolveContainer();
        if ($container->bound('translator')) {
            $translator = $container->make('translator');
            if ($translator instanceof Translator) {
                $key = 'form-builder::form-builder.errors.invalid_option';
                if ($translator->has($key)) {
                    $translated = $translator->get($key);
                    if (is_string($translated)) {
                        return $translated;
                    }
                }
            }
        }

        return 'The selected option is invalid.';
    }

    private function resolveValidatorFactory(): ValidatorFactory
    {
        if ($this->validatorFactory !== null) {
            return $this->validatorFactory;
        }

        $factory = $this->resolveContainer()->make('validator');
        if (! $factory instanceof ValidatorFactory) {
            throw new \RuntimeException('Validation factory is not bound in the container.');
        }

        return $factory;
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
