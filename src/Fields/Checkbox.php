<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class Checkbox extends AbstractOptionField
{
    protected bool $inline = false;

    protected ?string $description = null;

    protected mixed $checkedValue = true;

    protected mixed $uncheckedValue = false;

    protected bool $captureConsentSnapshot = false;

    protected ?string $consentText = null;

    public function getComponent(): string
    {
        return 'checkbox';
    }

    public function inline(bool $inline = true): static
    {
        $this->inline = $inline;

        return $this;
    }

    public function description(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function checkedValue(mixed $value): static
    {
        $this->checkedValue = $value;

        return $this;
    }

    public function uncheckedValue(mixed $value): static
    {
        $this->uncheckedValue = $value;

        return $this;
    }

    public function captureConsentSnapshot(bool $capture = true): static
    {
        $this->captureConsentSnapshot = $capture;

        return $this;
    }

    public function shouldCaptureConsentSnapshot(): bool
    {
        return $this->captureConsentSnapshot;
    }

    public function consentText(?string $text): static
    {
        $this->consentText = $text;

        return $this;
    }

    public function getConsentText(): ?string
    {
        return $this->consentText;
    }

    protected function validatesAgainstStaticOptions(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'inline' => $this->inline,
            'description' => $this->resolveLocalized($this->description),
            'checkedValue' => $this->checkedValue,
            'uncheckedValue' => $this->uncheckedValue,
            'captureConsentSnapshot' => $this->captureConsentSnapshot,
            'consentText' => $this->resolveLocalized($this->consentText),
        ];
    }
}
