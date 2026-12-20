<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Illuminate\Support\Str;

trait HasPresentation
{
    protected ?string $label = null;

    protected ?string $placeholder = null;

    protected ?string $hint = null;

    protected ?string $tooltip = null;

    protected ?string $prefix = null;

    protected ?string $suffix = null;

    protected ?string $icon = null;

    protected bool $copyable = false;

    protected ?string $wrapperClass = null;

    protected ?string $inputClass = null;

    protected ?string $inputMask = null;

    protected bool $unmaskOnSubmit = true;

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(): string
    {
        return $this->label ?? Str::headline($this->getName());
    }

    public function placeholder(?string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function getPlaceholder(): ?string
    {
        return $this->placeholder;
    }

    public function hint(?string $hint): static
    {
        $this->hint = $hint;

        return $this;
    }

    public function getHint(): ?string
    {
        return $this->hint;
    }

    public function tooltip(?string $tooltip): static
    {
        $this->tooltip = $tooltip;

        return $this;
    }

    public function getTooltip(): ?string
    {
        return $this->tooltip;
    }

    public function prefix(?string $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
    }

    public function getPrefix(): ?string
    {
        return $this->prefix;
    }

    public function suffix(?string $suffix): static
    {
        $this->suffix = $suffix;

        return $this;
    }

    public function getSuffix(): ?string
    {
        return $this->suffix;
    }

    public function icon(?string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function copyable(bool $copyable = true): static
    {
        $this->copyable = $copyable;

        return $this;
    }

    public function isCopyable(): bool
    {
        return $this->copyable;
    }

    public function wrapperClass(?string $class): static
    {
        $this->wrapperClass = $class;

        return $this;
    }

    public function getWrapperClass(): ?string
    {
        return $this->wrapperClass;
    }

    public function inputClass(?string $class): static
    {
        $this->inputClass = $class;

        return $this;
    }

    public function getInputClass(): ?string
    {
        return $this->inputClass;
    }

    public function inputMask(?string $mask, bool $unmaskOnSubmit = true): static
    {
        $this->inputMask = $mask;
        $this->unmaskOnSubmit = $unmaskOnSubmit;

        return $this;
    }

    public function getInputMask(): ?string
    {
        return $this->inputMask;
    }

    public function unmaskOnSubmit(bool $unmask = true): static
    {
        $this->unmaskOnSubmit = $unmask;

        return $this;
    }

    public function shouldUnmaskOnSubmit(): bool
    {
        return $this->unmaskOnSubmit;
    }
}
