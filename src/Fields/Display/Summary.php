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
     * @param list<string> $fields
     */
    public function includeFields(array $fields): static
    {
        $this->includeFields = array_values($fields);

        return $this;
    }

    /**
     * @param list<string> $fields
     */
    public function excludeFields(array $fields): static
    {
        $this->excludeFields = array_values($fields);

        return $this;
    }

    public function emptyMessage(?string $message): static
    {
        $this->emptyMessage = $message;

        return $this;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'title' => $this->title,
            'includeFields' => $this->includeFields,
            'excludeFields' => $this->excludeFields,
            'emptyMessage' => $this->emptyMessage,
        ];
    }
}
