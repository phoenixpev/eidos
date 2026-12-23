<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Display;

use Eidos\Forms\Fields\AbstractDisplayElement;

class Summary extends AbstractDisplayElement
{
    protected ?string $title = null;

    /** @var list<string> */
    protected array $includeFields = [];

    /** @var list<string> */
    protected array $excludeFields = [];

    protected ?string $emptyMessage = null;

    protected bool $changeLinks = false;

    public function getComponent(): string
    {
        return 'summary';
    }

    public function title(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    /**
     * @param  list<string>  $fields
     */
    public function includeFields(array $fields): static
    {
        $this->includeFields = $fields;

        return $this;
    }

    /**
     * @param  list<string>  $fields
     */
    public function excludeFields(array $fields): static
    {
        $this->excludeFields = $fields;

        return $this;
    }

    public function emptyMessage(?string $message): static
    {
        $this->emptyMessage = $message;

        return $this;
    }

    public function changeLinks(bool $enabled = true): static
    {
        $this->changeLinks = $enabled;

        return $this;
    }

    public function isChangeLinksEnabled(): bool
    {
        return $this->changeLinks;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $props = [
            'title' => $this->title,
            'includeFields' => $this->includeFields,
            'excludeFields' => $this->excludeFields,
            'emptyMessage' => $this->emptyMessage,
        ];

        if ($this->changeLinks) {
            $props['changeLinks'] = true;
        }

        return $props;
    }
}
