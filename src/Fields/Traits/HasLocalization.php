<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Translation\Translator;

trait HasLocalization
{
    protected ?string $locale = null;

    protected ?string $timezone = null;

    protected bool $translateLabel = false;

    public function locale(?string $locale): static
    {
        $this->locale = $locale;

        return $this;
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    public function timezone(?string $timezone): static
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function getTimezone(): ?string
    {
        return $this->timezone;
    }

    public function translateLabel(bool $translate = true): static
    {
        $this->translateLabel = $translate;

        return $this;
    }

    public function shouldTranslateLabel(): bool
    {
        return $this->translateLabel;
    }

    protected function resolveLocalized(?string $value): ?string
    {
        if (! $this->translateLabel || $value === null || $value === '') {
            return $value;
        }

        $container = IlluminateContainer::getInstance();
        if (! $container->bound('translator')) {
            return $value;
        }

        $translator = $container->make('translator');
        if (! $translator instanceof Translator) {
            return $value;
        }

        $translated = $translator->get($value, [], $this->locale);

        return is_string($translated) ? $translated : $value;
    }
}
