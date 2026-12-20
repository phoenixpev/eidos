<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

final readonly class ConfirmDialog
{
    private function __construct(
        public string $title,
        public string $description,
        public string $confirmLabel,
        public string $cancelLabel,
        public bool $destructive,
    ) {}

    public static function make(
        string $title,
        string $description = '',
        string $confirmLabel = 'Confirm',
        string $cancelLabel = 'Cancel',
        bool $destructive = false,
    ): self {
        return new self(
            title: $title,
            description: $description,
            confirmLabel: $confirmLabel,
            cancelLabel: $cancelLabel,
            destructive: $destructive,
        );
    }

    /**
     * @return array{
     *     title: string,
     *     description: string,
     *     confirmLabel: string,
     *     cancelLabel: string,
     *     destructive: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'description' => $this->description,
            'confirmLabel' => $this->confirmLabel,
            'cancelLabel' => $this->cancelLabel,
            'destructive' => $this->destructive,
        ];
    }
}
