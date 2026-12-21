<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Contracts\ProvidesFakeData;
use Eidos\Forms\Contracts\ProvidesJsonSchema;
use Eidos\Forms\Contracts\ProvidesLintChecks;

class OtpInput extends AbstractField implements ProvidesFakeData, ProvidesJsonSchema, ProvidesLintChecks
{
    private const MIN_LENGTH = 4;

    private const MAX_LENGTH = 12;

    protected int $length = 6;

    protected bool $alphanumeric = false;

    protected bool $maskInput = false;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->excludeFromAutosave(true)
            ->excludeFromDrafts(true)
            ->redacted(true)
            ->sensitive(true);
    }

    public function getComponent(): string
    {
        return 'otp';
    }

    public function length(int $length = 6): static
    {
        $this->length = max(self::MIN_LENGTH, min(self::MAX_LENGTH, $length));

        return $this;
    }

    public function getLength(): int
    {
        return $this->length;
    }

    public function alphanumeric(bool $allow = true): static
    {
        $this->alphanumeric = $allow;

        return $this;
    }

    public function isAlphanumeric(): bool
    {
        return $this->alphanumeric;
    }

    public function maskInput(bool $mask = true): static
    {
        $this->maskInput = $mask;

        return $this;
    }

    public function isMasked(): bool
    {
        return $this->maskInput;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);

        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        if (! in_array('string', $rules, true)) {
            $rules[] = 'string';
        }

        $charClass = $this->alphanumeric ? '[A-Za-z0-9]' : '[0-9]';
        $rules[] = 'regex:/\A'.$charClass.'{'.$this->length.'}\z/';

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function toJsonSchemaProperty(): array
    {
        $charClass = $this->alphanumeric ? '[A-Za-z0-9]' : '[0-9]';

        return [
            'type' => 'string',
            'minLength' => $this->length,
            'maxLength' => $this->length,
            'pattern' => '^'.$charClass.'{'.$this->length.'}$',
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generateFakeValue(int $seed, array $context = []): mixed
    {
        return substr('123456789012', 0, $this->length);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{
     *     rule: string,
     *     severity: 'error'|'warning',
     *     path: string|null,
     *     message: string,
     *     meta: array<string, mixed>,
     * }>
     */
    public function lintIssues(string $path, array $context = []): array
    {
        if ($this->length < self::MIN_LENGTH || $this->length > self::MAX_LENGTH) {
            return [
                [
                    'rule' => 'invalid_otp_length',
                    'severity' => 'error',
                    'path' => $path,
                    'message' => "OtpInput field [{$path}] length ({$this->length}) must be between 4 and 12.",
                    'meta' => [
                        'length' => $this->length,
                    ],
                ],
            ];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'length' => $this->length,
            'alphanumeric' => $this->alphanumeric,
            'maskInput' => $this->maskInput,
        ];
    }
}
