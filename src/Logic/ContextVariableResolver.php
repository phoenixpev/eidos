<?php

declare(strict_types=1);

namespace Eidos\Forms\Logic;

use Closure;
use Eidos\Forms\Events\ContextVariablesResolved;
use Eidos\Forms\Exceptions\ContextVariableResolutionException;
use Eidos\Forms\Exceptions\InvalidContextVariableException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Resolves, validates, and serializes `$context.*` and `$user.*` variables (E10 §3).
 */
final class ContextVariableResolver
{
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,63}\z/';

    public const SENSITIVE_KEY_PATTERN = '/(pass|secret|token|key|ssn|iban|card)/i';

    public const DEFAULT_MAX_BYTES = 4096;

    public const DEFAULT_MAX_LIST_ITEMS = 100;

    public function __construct(
        private readonly ?Dispatcher $events = null,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
        private readonly int $maxListItems = self::DEFAULT_MAX_LIST_ITEMS,
    ) {}

    /**
     * Resolve all declared context and user variables (render time).
     * Dispatches ContextVariablesResolved with keys only (zero values).
     *
     * @param  array<string, ContextVariable|Closure|string|int|float|bool|array<int|string, mixed>|null>  $contextDefinitions
     * @param  array<int|string, string|Closure>  $userExposure
     * @param  list<string>  $globalUserAllowlist
     * @return array{
     *     context: array<string, string|int|float|bool|list<string|int|float|bool|null>|null>,
     *     user: array<string, string|int|float|bool|list<string|int|float|bool|null>|null>,
     *     perRequest: array{context: list<string>, user: list<string>},
     * }
     */
    public function resolveAll(
        string $formKey,
        array $contextDefinitions,
        array $userExposure,
        ?Request $request = null,
        ?Authenticatable $user = null,
        array $globalUserAllowlist = [],
        bool $dispatchEvent = true,
    ): array {
        $resolvedUser = $user ?? $request?->user();
        $contextValues = [];
        $perRequestContext = [];

        foreach ($contextDefinitions as $key => $definition) {
            self::assertValidKey($key);
            $var = $definition instanceof ContextVariable ? $definition : ContextVariable::make($definition);
            if ($var->isPerRequest()) {
                $perRequestContext[] = $key;
            }
            $contextValues[$key] = $this->resolveContextValue($key, $var, $request, $resolvedUser);
        }

        $userValues = $this->resolveUserVariables($userExposure, $globalUserAllowlist, $resolvedUser, $request);

        $this->assertWithinByteLimit($contextValues, $userValues);

        if ($dispatchEvent && $this->events !== null) {
            $this->events->dispatch(new ContextVariablesResolved(
                formKey: $formKey,
                contextKeys: array_keys($contextValues),
                userKeys: array_keys($userValues),
                perRequest: false,
            ));
        }

        return [
            'context' => $contextValues,
            'user' => $userValues,
            'perRequest' => [
                'context' => $perRequestContext,
                'user' => [],
            ],
        ];
    }

    /**
     * Re-resolve only `perRequest()` context variables (and any newly added keys missing from token).
     *
     * @param  array<string, ContextVariable|Closure|string|int|float|bool|array<int|string, mixed>|null>  $contextDefinitions
     * @param  array<string, mixed>  $frozenContext
     * @return array{
     *     context: array<string, string|int|float|bool|list<string|int|float|bool|null>|null>,
     *     changed: bool,
     * }
     */
    public function resolvePerRequest(
        string $formKey,
        array $contextDefinitions,
        array $frozenContext,
        ?Request $request = null,
        ?Authenticatable $user = null,
        bool $dispatchEvent = false,
    ): array {
        $resolvedUser = $user ?? $request?->user();
        $merged = [];
        $changed = false;
        $resolvedKeys = [];

        foreach ($contextDefinitions as $key => $definition) {
            self::assertValidKey($key);
            $var = $definition instanceof ContextVariable ? $definition : ContextVariable::make($definition);
            $hasTokenValue = array_key_exists($key, $frozenContext);

            if ($var->isPerRequest() || ! $hasTokenValue) {
                $fresh = $this->resolveContextValue($key, $var, $request, $resolvedUser);
                $merged[$key] = $fresh;
                $resolvedKeys[] = $key;
                if (! $hasTokenValue || $fresh !== $frozenContext[$key]) {
                    $changed = true;
                }
            } else {
                $merged[$key] = $this->validateValue($key, $frozenContext[$key]);
            }
        }

        $this->assertWithinByteLimit($merged, ['authenticated' => $resolvedUser !== null]);

        if ($dispatchEvent && $resolvedKeys !== [] && $this->events !== null) {
            $this->events->dispatch(new ContextVariablesResolved(
                formKey: $formKey,
                contextKeys: $resolvedKeys,
                userKeys: [],
                perRequest: true,
            ));
        }

        return [
            'context' => $merged,
            'changed' => $changed,
        ];
    }

    /**
     * Validate `$hidden` safety on exposed user attribute names against a user model instance.
     *
     * @param  array<int|string, string|Closure>  $userExposure
     * @param  list<string>  $globalUserAllowlist
     */
    public static function assertNoHiddenUserAttributes(
        array $userExposure,
        array $globalUserAllowlist,
        ?Model $userModel,
    ): void {
        if ($userModel === null) {
            return;
        }

        $hidden = $userModel->getHidden();
        if ($hidden === []) {
            return;
        }

        $check = static function (string $attribute) use ($hidden): void {
            if (in_array($attribute, $hidden, true)) {
                throw new InvalidContextVariableException(
                    "User attribute [{$attribute}] is listed in \$hidden and cannot be exposed as a context variable.",
                    'E_SENSITIVE_SOURCE',
                    ['attribute' => $attribute],
                );
            }
        };

        foreach ($globalUserAllowlist as $attribute) {
            $check($attribute);
        }

        foreach ($userExposure as $key => $spec) {
            if (is_int($key) && is_string($spec)) {
                $check($spec);
            }
        }
    }

    public static function assertValidKey(string $key): void
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidContextVariableException(
                "Context variable key [{$key}] must match ".self::KEY_PATTERN.'.',
                'invalid_context_variable',
                ['key' => $key],
            );
        }
    }

    /**
     * Compute a deterministic SHA-256 hash over canonical JSON of variables for `contextToken.varsHash`.
     *
     * @param  array<string, mixed>  $variables
     */
    public static function hashVariables(array $variables): string
    {
        $canonical = self::canonicalizeForJson($variables);
        $encoded = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash('sha256', is_string($encoded) ? $encoded : '{}');
    }

    /**
     * @param  array<int|string, string|Closure>  $userExposure
     * @param  list<string>  $globalUserAllowlist
     * @return array<string, string|int|float|bool|list<string|int|float|bool|null>|null>
     */
    private function resolveUserVariables(
        array $userExposure,
        array $globalUserAllowlist,
        ?Authenticatable $user,
        ?Request $request,
    ): array {
        $values = [
            'authenticated' => $user !== null,
        ];

        $userModel = $user instanceof Model ? $user : null;
        self::assertNoHiddenUserAttributes($userExposure, $globalUserAllowlist, $userModel);

        foreach ($globalUserAllowlist as $attribute) {
            self::assertValidKey($attribute);
            if ($attribute === 'authenticated') {
                continue;
            }
            $raw = $this->readUserAttribute($user, $attribute);
            $values[$attribute] = $this->validateValue('user.'.$attribute, $raw);
        }

        foreach ($userExposure as $key => $spec) {
            if (is_int($key) && is_string($spec)) {
                self::assertValidKey($spec);
                if ($spec === 'authenticated') {
                    continue;
                }
                $raw = $this->readUserAttribute($user, $spec);
                $values[$spec] = $this->validateValue('user.'.$spec, $raw);
            } elseif (is_string($key) && $spec instanceof Closure) {
                self::assertValidKey($key);
                if ($key === 'authenticated') {
                    continue;
                }
                if ($user === null) {
                    $values[$key] = null;

                    continue;
                }
                try {
                    $raw = $spec($user, $request);
                } catch (\Throwable $e) {
                    throw new ContextVariableResolutionException(
                        "Failed to resolve user context variable [\$user.{$key}].",
                        ['key' => $key],
                        $e,
                    );
                }
                $values[$key] = $this->validateValue('user.'.$key, $raw);
            } else {
                throw new InvalidContextVariableException(
                    'Invalid exposeUser() entry; expected attribute name string or key => Closure.',
                );
            }
        }

        return $values;
    }

    private function readUserAttribute(?Authenticatable $user, string $attribute): mixed
    {
        if ($user === null) {
            return null;
        }

        if ($user instanceof Model) {
            return $user->getAttribute($attribute);
        }

        return $user->{$attribute} ?? null;
    }

    /**
     * @return string|int|float|bool|list<string|int|float|bool|null>|null
     */
    private function resolveContextValue(
        string $key,
        ContextVariable $variable,
        ?Request $request,
        ?Authenticatable $user,
    ): string|int|float|bool|array|null {
        $resolver = $variable->getResolver();

        if ($resolver instanceof Closure) {
            try {
                $raw = $resolver($request, $user);
            } catch (\Throwable $e) {
                throw new ContextVariableResolutionException(
                    "Failed to resolve context variable [\$context.{$key}].",
                    ['key' => $key],
                    $e,
                );
            }
        } else {
            $raw = $resolver;
        }

        return $this->validateValue('context.'.$key, $raw);
    }

    /**
     * @return string|int|float|bool|list<string|int|float|bool|null>|null
     */
    private function validateValue(string $label, mixed $value): string|int|float|bool|array|null
    {
        if ($value === null || is_bool($value) || is_string($value) || is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidContextVariableException(
                    "Context variable [{$label}] must be a finite number.",
                    'invalid_context_variable',
                    ['key' => $label],
                );
            }

            return $value == 0.0 ? 0.0 : $value;
        }

        if (is_array($value)) {
            if ($value !== [] && ! array_is_list($value)) {
                throw new InvalidContextVariableException(
                    "Context variable [{$label}] cannot be a map/associative array; only scalars and lists of scalars are allowed.",
                    'invalid_context_variable',
                    ['key' => $label],
                );
            }

            if (count($value) > $this->maxListItems) {
                throw new InvalidContextVariableException(
                    "Context variable [{$label}] exceeds maximum list length of {$this->maxListItems}.",
                    'invalid_context_variable',
                    ['key' => $label, 'maxListItems' => $this->maxListItems],
                );
            }

            /** @var list<string|int|float|bool|null> $list */
            $list = [];
            foreach ($value as $item) {
                if (
                    $item !== null
                    && ! is_bool($item)
                    && ! is_string($item)
                    && ! is_int($item)
                    && ! (is_float($item) && is_finite($item))
                ) {
                    throw new InvalidContextVariableException(
                        "Context variable [{$label}] list items must be JSON scalars.",
                        'invalid_context_variable',
                        ['key' => $label],
                    );
                }
                $list[] = is_float($item) && $item == 0.0 ? 0.0 : $item;
            }

            return $list;
        }

        throw new InvalidContextVariableException(
            "Context variable [{$label}] must be a JSON scalar or list of scalars.",
            'invalid_context_variable',
            ['key' => $label],
        );
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $user
     */
    private function assertWithinByteLimit(array $context, array $user): void
    {
        $canonical = self::canonicalizeForJson([
            'context' => $context,
            'user' => $user,
        ]);
        $encoded = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $bytes = is_string($encoded) ? strlen($encoded) : 0;

        if ($bytes > $this->maxBytes) {
            throw new InvalidContextVariableException(
                "Serialized context variables ({$bytes} bytes) exceed maximum size of {$this->maxBytes} bytes.",
                'context_variables_too_large',
                ['bytes' => $bytes, 'maxBytes' => $this->maxBytes],
            );
        }
    }

    private static function canonicalizeForJson(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::canonicalizeForJson(...), $value);
        }

        ksort($value);
        foreach ($value as $k => $v) {
            $value[$k] = self::canonicalizeForJson($v);
        }

        return $value;
    }
}
