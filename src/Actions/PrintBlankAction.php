<?php

declare(strict_types=1);

namespace Eidos\Forms\Actions;

use InvalidArgumentException;

final class PrintBlankAction extends AbstractAction
{
    private string $format = 'html';

    private function __construct(string $label, string $name)
    {
        parent::__construct(
            name: $name,
            label: $label,
            loadingLabel: 'Preparing blank copy...',
            variant: 'outline',
        );
    }

    public static function make(?string $label = null, string $name = 'print_blank'): self
    {
        return new self($label ?? 'Print a blank copy', $name);
    }

    public function getType(): string
    {
        return 'print_blank';
    }

    public function format(string $format): static
    {
        $normalized = strtolower(trim($format));
        if (! in_array($normalized, ['html', 'pdf'], true)) {
            throw new InvalidArgumentException("Invalid blank print format [{$format}]. Expected 'html' or 'pdf'.");
        }

        $this->format = $normalized;

        return $this;
    }

    public function getFormat(): string
    {
        return $this->format;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function toArray(array $context = []): array
    {
        $data = parent::toArray($context);
        $data['format'] = $this->format;

        return $data;
    }
}
