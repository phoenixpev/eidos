<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Fields\Traits\HasDuplicateCheck;
use Eidos\Forms\Fields\Traits\HasModeration;
use Eidos\Forms\Fields\Traits\HasQuizScoring;
use Eidos\Forms\Fields\Traits\HasVerification;

class TextInput extends AbstractField
{
    use HasDuplicateCheck;
    use HasModeration;
    use HasQuizScoring;
    use HasVerification;

    protected string $type = 'text';

    protected ?int $minLength = null;

    protected ?int $maxLength = null;

    protected ?string $pattern = null;

    protected ?string $autocomplete = null;

    protected bool $autofocus = false;

    protected bool $showCharacterCount = false;

    public function getComponent(): string
    {
        return 'text';
    }

    public function type(string $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function email(): static
    {
        $this->type = 'email';

        return $this;
    }

    public function url(): static
    {
        $this->type = 'url';

        return $this;
    }

    public function tel(): static
    {
        $this->type = 'tel';

        return $this;
    }

    public function search(): static
    {
        $this->type = 'search';

        return $this;
    }

    public function minLength(?int $length): static
    {
        $this->minLength = $length !== null ? max(0, $length) : null;

        return $this;
    }

    public function maxLength(?int $length): static
    {
        $this->maxLength = $length !== null ? max(0, $length) : null;

        return $this;
    }

    public function pattern(?string $pattern): static
    {
        $this->pattern = $pattern;

        return $this;
    }

    public function autocomplete(?string $autocomplete): static
    {
        $this->autocomplete = $autocomplete;

        return $this;
    }

    public function autofocus(bool $autofocus = true): static
    {
        $this->autofocus = $autofocus;

        return $this;
    }

    public function showCharacterCount(bool $show = true): static
    {
        $this->showCharacterCount = $show;

        return $this;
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

        if ($this->type === 'email' && ! in_array('email', $rules, true)) {
            $rules[] = 'email';
        }

        if ($this->type === 'url' && ! in_array('url', $rules, true)) {
            $rules[] = 'url';
        }

        if ($this->minLength !== null) {
            $rules[] = "min:{$this->minLength}";
        }

        if ($this->maxLength !== null) {
            $rules[] = "max:{$this->maxLength}";
        }

        if ($this->pattern !== null && $this->pattern !== '') {
            $hasDelimiters = preg_match('/^\/.*\/[imsxuADSUXJu]*$/s', $this->pattern) === 1;
            $regex = $hasDelimiters
                ? $this->pattern
                : '/'.str_replace('/', '\/', $this->pattern).'/u';
            $rules[] = "regex:{$regex}";
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'type' => $this->type,
            'minLength' => $this->minLength,
            'maxLength' => $this->maxLength,
            'pattern' => $this->pattern,
            'autocomplete' => $this->autocomplete,
            'autofocus' => $this->autofocus,
            'showCharacterCount' => $this->showCharacterCount,
        ];
    }
}
