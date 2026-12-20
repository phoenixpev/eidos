<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Display;

use Eidos\Forms\Fields\AbstractDisplayElement;

class Alert extends AbstractDisplayElement
{
    private const ALLOWED_VARIANTS = ['info', 'success', 'warning', 'danger'];

    protected string $variant = 'info';

    protected ?string $title = null;

    protected string $body = '';

    protected ?string $icon = null;

    protected bool $dismissible = false;

    public function getComponent(): string
    {
        return 'alert';
    }

    public function variant(string $variant): static
    {
        if (! in_array($variant, self::ALLOWED_VARIANTS, true)) {
            throw new \InvalidArgumentException("Invalid alert variant [{$variant}].");
        }

        $this->variant = $variant;

        return $this;
    }

    public function info(): static
    {
        return $this->variant('info');
    }

    public function success(): static
    {
        return $this->variant('success');
    }

    public function warning(): static
    {
        return $this->variant('warning');
    }

    public function danger(): static
    {
        return $this->variant('danger');
    }

    public function title(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function body(string $body): static
    {
        $this->body = $body;

        return $this;
    }

    public function icon(?string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function dismissible(bool $dismissible = true): static
    {
        $this->dismissible = $dismissible;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'variant' => $this->variant,
            'title' => $this->title,
            'body' => $this->body,
            'icon' => $this->icon,
            'dismissible' => $this->dismissible,
        ];
    }
}
