<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

trait HasSecurity
{
    protected bool $encrypted = false;

    protected bool $encryptOnModel = false;

    protected bool $redacted = false;

    protected bool $sensitive = false;

    protected bool $excludeFromDrafts = false;

    protected bool $excludeFromAutosave = false;

    protected bool $excludeFromSubmissionStore = false;

    public function encrypted(bool $encrypted = true, bool $encryptOnModel = false): static
    {
        $this->encrypted = $encrypted;
        $this->encryptOnModel = $encrypted && $encryptOnModel;
        $this->markExplicitPrivacyAttribute('encrypted');

        return $this;
    }

    public function isEncrypted(): bool
    {
        return $this->encrypted;
    }

    public function shouldEncryptOnModel(): bool
    {
        return $this->encrypted && $this->encryptOnModel;
    }

    public function redacted(bool $redacted = true): static
    {
        $this->redacted = $redacted;
        $this->markExplicitPrivacyAttribute('redacted');

        return $this;
    }

    public function isRedacted(): bool
    {
        return $this->redacted;
    }

    public function sensitive(bool $sensitive = true): static
    {
        $this->sensitive = $sensitive;
        $this->markExplicitPrivacyAttribute('sensitive');

        return $this;
    }

    public function isSensitive(): bool
    {
        return $this->sensitive;
    }

    public function excludeFromDrafts(bool $exclude = true): static
    {
        $this->excludeFromDrafts = $exclude;
        $this->markExplicitPrivacyAttribute('excludeFromDrafts');

        return $this;
    }

    public function isExcludedFromDrafts(): bool
    {
        return $this->excludeFromDrafts;
    }

    public function excludeFromAutosave(bool $exclude = true): static
    {
        $this->excludeFromAutosave = $exclude;
        $this->markExplicitPrivacyAttribute('excludeFromAutosave');

        return $this;
    }

    public function isExcludedFromAutosave(): bool
    {
        return $this->excludeFromAutosave;
    }

    public function excludeFromSubmissionStore(bool $exclude = true): static
    {
        $this->excludeFromSubmissionStore = $exclude;

        return $this;
    }

    public function isExcludedFromSubmissionStore(): bool
    {
        return $this->excludeFromSubmissionStore;
    }
}
