<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms\Config;

use InvalidArgumentException;

final readonly class PartialCaptureConfig
{
    /** @var list<string> */
    public array $fields;

    /**
     * @param  list<string>  $fields
     */
    public function __construct(
        public bool $enabled = false,
        public int $ttlDays = 14,
        array $fields = [],
        public bool $onStepChange = true,
        public bool $onBlur = false,
    ) {
        if ($this->ttlDays < 1 || $this->ttlDays > 365) {
            throw new InvalidArgumentException(
                "Invalid partial capture ttlDays [{$this->ttlDays}]. Expected an integer between 1 and 365.",
            );
        }

        $this->fields = self::normalizeFields($fields);
    }

    /**
     * Serialize to the Spec §3.6 `FormPartialCaptureConfig` client payload shape.
     *
     * @return array{
     *     enabled: bool,
     *     endpoint: string|null,
     *     fields: list<string>,
     *     onStepChange: bool,
     *     onBlur: bool,
     * }
     */
    public function toClientArray(?string $endpoint = null): array
    {
        $normalizedEndpoint = $endpoint !== null ? trim($endpoint) : '';

        return [
            'enabled' => $this->enabled,
            'endpoint' => $normalizedEndpoint !== '' ? $normalizedEndpoint : null,
            'fields' => $this->fields,
            'onStepChange' => $this->onStepChange,
            'onBlur' => $this->onBlur,
        ];
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    private static function normalizeFields(array $fields): array
    {
        $normalized = [];
        /** @var array<string, true> $seen */
        $seen = [];

        foreach ($fields as $field) {
            $trimmed = trim($field);
            if ($trimmed === '' || isset($seen[$trimmed])) {
                continue;
            }

            $seen[$trimmed] = true;
            $normalized[] = $trimmed;
        }

        return $normalized;
    }
}
