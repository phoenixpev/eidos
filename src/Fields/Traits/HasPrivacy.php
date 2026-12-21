<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Eidos\Forms\Enums\PiiCategory;

trait HasPrivacy
{
    protected ?PiiCategory $piiCategory = null;

    protected bool $isSubjectIdentifier = false;

    public function pii(PiiCategory|string $category): static
    {
        $this->piiCategory = $category instanceof PiiCategory
            ? $category
            : PiiCategory::from($category);

        return $this;
    }

    public function getPiiCategory(): ?PiiCategory
    {
        return $this->piiCategory;
    }

    public function subjectIdentifier(bool $isIdentifier = true): static
    {
        $this->isSubjectIdentifier = $isIdentifier;

        return $this;
    }

    public function isSubjectIdentifier(): bool
    {
        return $this->isSubjectIdentifier;
    }
}
