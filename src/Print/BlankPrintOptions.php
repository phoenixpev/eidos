<?php

declare(strict_types=1);

namespace Eidos\Forms\Print;

use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;

final class BlankPrintOptions
{
    private bool $asGuest = false;

    private ?Authenticatable $user = null;

    private NumberingStyle $numbering = NumberingStyle::Hierarchical;

    private int $repeaterRows = 3;

    private bool $includeConditionalNotes = true;

    private string $paper = 'a4';

    private ?string $locale = null;

    private BlankOptions $remoteOptions;

    private ?string $pdfDriver = null;

    private function __construct()
    {
        $this->remoteOptions = BlankOptions::writeIn();
    }

    public static function make(): self
    {
        return new self;
    }

    public static function fromConfig(): self
    {
        $options = new self;

        if (function_exists('config')) {
            $paper = config('form-builder.print.blank.paper', 'a4');
            if (is_string($paper) && in_array(strtolower(trim($paper)), ['a4', 'letter'], true)) {
                $options->paper = strtolower(trim($paper));
            }

            $numbering = config('form-builder.print.blank.numbering', 'hierarchical');
            if (is_string($numbering)) {
                $options->numbering = NumberingStyle::tryFrom(strtolower(trim($numbering))) ?? NumberingStyle::Hierarchical;
            }

            $rows = config('form-builder.print.blank.repeater_rows', 3);
            if (is_int($rows) && $rows >= 0) {
                $options->repeaterRows = $rows;
            }

            $conditionalNotes = config('form-builder.print.blank.conditional_notes', true);
            if (is_bool($conditionalNotes)) {
                $options->includeConditionalNotes = $conditionalNotes;
            }

            $remoteMode = config('form-builder.print.blank.remote_options', 'write_in');
            $limit = config('form-builder.print.blank.list_top_limit', 10);
            if (is_string($remoteMode)) {
                $options->remoteOptions = BlankOptions::fromMode($remoteMode, is_int($limit) && $limit > 0 ? $limit : 10);
            }

            $driver = config('form-builder.print.blank.pdf_driver');
            if (is_string($driver) && trim($driver) !== '') {
                $options->pdfDriver = trim($driver);
            }
        }

        return $options;
    }

    public function asGuest(bool $guest = true): static
    {
        $this->asGuest = $guest;
        if ($guest) {
            $this->user = null;
        }

        return $this;
    }

    public function forUser(?Authenticatable $user): static
    {
        $this->user = $user;
        $this->asGuest = $user === null;

        return $this;
    }

    public function numbering(NumberingStyle $style): static
    {
        $this->numbering = $style;

        return $this;
    }

    public function repeaterRows(int $rows): static
    {
        $this->repeaterRows = max(0, min(50, $rows));

        return $this;
    }

    public function includeConditionalNotes(bool $include = true): static
    {
        $this->includeConditionalNotes = $include;

        return $this;
    }

    public function paper(string $paper): static
    {
        $normalized = strtolower(trim($paper));
        if (! in_array($normalized, ['a4', 'letter'], true)) {
            throw new InvalidArgumentException("Invalid blank print paper [{$paper}]. Expected 'a4' or 'letter'.");
        }

        $this->paper = $normalized;

        return $this;
    }

    public function locale(?string $locale): static
    {
        $this->locale = $locale !== null && trim($locale) !== '' ? trim($locale) : null;

        return $this;
    }

    public function remoteOptions(BlankOptions $options): static
    {
        $this->remoteOptions = $options;

        return $this;
    }

    public function pdfDriver(?string $driver): static
    {
        $this->pdfDriver = $driver !== null && trim($driver) !== '' ? trim($driver) : null;

        return $this;
    }

    public function isGuest(): bool
    {
        return $this->asGuest;
    }

    public function getUser(): ?Authenticatable
    {
        return $this->user;
    }

    public function getNumbering(): NumberingStyle
    {
        return $this->numbering;
    }

    public function getRepeaterRows(): int
    {
        return $this->repeaterRows;
    }

    public function shouldIncludeConditionalNotes(): bool
    {
        return $this->includeConditionalNotes;
    }

    public function getPaper(): string
    {
        return $this->paper;
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    public function getRemoteOptions(): BlankOptions
    {
        return $this->remoteOptions;
    }

    public function getPdfDriver(): ?string
    {
        return $this->pdfDriver;
    }
}
