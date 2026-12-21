<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation;

use Eidos\Forms\Enums\SoftValidationMode;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;

final class SoftValidator
{
    public function __construct(
        private readonly ?ValidatorFactory $validatorFactory = null,
        private readonly ?Container $container = null,
    ) {}

    /**
     * Evaluate compiled soft rules against cleaned, sanitized, formula-evaluated state.
     *
     * @param  array<string, list<mixed>>  $softRules
     * @param  array<string, string>  $softMessages
     * @param  array<string, string>  $attributes
     * @param  array<string, mixed>  $data
     * @param  array<string, SoftValidationMode>  $fieldModes
     * @param  list<string>|null  $onlyKeys
     * @param  array<string, list<string>>  $hardErrors
     * @return array{
     *     warnings: array<string, list<string>>,
     *     requiredWarnings: list<string>,
     *     warningModes: array<string, string>,
     * }
     */
    public function validate(
        array $softRules,
        array $softMessages,
        array $attributes,
        array $data,
        SoftValidationMode $defaultMode = SoftValidationMode::Informational,
        array $fieldModes = [],
        ?array $onlyKeys = null,
        array $hardErrors = [],
    ): array {
        if ($softRules === []) {
            return [
                'warnings' => [],
                'requiredWarnings' => [],
                'warningModes' => [],
            ];
        }

        $validator = $this->resolveValidatorFactory()->make(
            $data,
            $softRules,
            $softMessages,
            $attributes,
        );

        /** @var array<string, list<string>> $warnings */
        $warnings = [];
        /** @var list<string> $requiredWarnings */
        $requiredWarnings = [];
        /** @var array<string, string> $warningModes */
        $warningModes = [];
        /** @var array<string, true> $seenTokens */
        $seenTokens = [];

        foreach ($validator->errors()->messages() as $key => $messages) {
            if (! $this->matchesOnlyKeys($key, $onlyKeys)) {
                continue;
            }

            if (isset($hardErrors[$key]) && $hardErrors[$key] !== []) {
                continue;
            }

            $normalizedMessages = array_values(array_map('strval', $messages));
            if ($normalizedMessages === []) {
                continue;
            }

            $mode = $fieldModes[$key] ?? $defaultMode;
            $warnings[$key] = $normalizedMessages;
            $warningModes[$key] = $mode->value;

            if ($mode === SoftValidationMode::RequireAcknowledgement) {
                foreach ($normalizedMessages as $message) {
                    $token = self::tokenFor($key, $message);
                    if (! isset($seenTokens[$token])) {
                        $seenTokens[$token] = true;
                        $requiredWarnings[] = $token;
                    }
                }
            }
        }

        return [
            'warnings' => $warnings,
            'requiredWarnings' => $requiredWarnings,
            'warningModes' => $warningModes,
        ];
    }

    /**
     * Deterministic token format: "{path}:{sha256_prefix_12}".
     */
    public static function tokenFor(string $path, string $message): string
    {
        return $path.':'.substr(hash('sha256', $path."\0".$message), 0, 12);
    }

    /**
     * @param  list<string>  $requiredWarnings
     * @param  list<string>  $acknowledgedWarnings
     * @return list<string>
     */
    public static function unacknowledgedTokens(array $requiredWarnings, array $acknowledgedWarnings): array
    {
        return array_values(array_diff($requiredWarnings, $acknowledgedWarnings));
    }

    public static function extractPathFromToken(string $token): ?string
    {
        $separator = strrpos($token, ':');
        if ($separator === false || $separator === 0) {
            return null;
        }

        $hash = substr($token, $separator + 1);
        if (strlen($hash) !== 12 || ! ctype_xdigit($hash) || strtolower($hash) !== $hash) {
            return null;
        }

        return substr($token, 0, $separator);
    }

    /**
     * Match exact keys as well as descendants (e.g. `items` retains `items.0.discount` warnings).
     *
     * @param  list<string>|null  $onlyKeys
     */
    private function matchesOnlyKeys(string $warningKey, ?array $onlyKeys): bool
    {
        if ($onlyKeys === null) {
            return true;
        }

        foreach ($onlyKeys as $allowed) {
            $trimmed = trim($allowed);
            if ($trimmed === '') {
                continue;
            }

            if ($warningKey === $trimmed || str_starts_with($warningKey, "{$trimmed}.")) {
                return true;
            }
        }

        return false;
    }

    private function resolveValidatorFactory(): ValidatorFactory
    {
        if ($this->validatorFactory !== null) {
            return $this->validatorFactory;
        }

        return $this->resolveContainer()->make('validator');
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
