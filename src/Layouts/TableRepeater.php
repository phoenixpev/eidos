<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use InvalidArgumentException;

final class TableRepeater extends Repeater
{
    /** @var list<'sm'|'md'|'lg'|'xl'> */
    public const ALLOWED_BREAKPOINTS = ['sm', 'md', 'lg', 'xl'];

    /** @var 'sm'|'md'|'lg'|'xl'|null */
    protected ?string $stackOnMobile = null;

    public function getComponent(): string
    {
        return 'table_repeater';
    }

    /**
     * Stack table rows into mobile cards below the given breakpoint.
     * `true` defaults to `'md'` (< 768px); `false` disables stacking.
     */
    public function stackOnMobile(bool|string $breakpoint = true): static
    {
        if (is_bool($breakpoint)) {
            $this->stackOnMobile = $breakpoint ? 'md' : null;

            return $this;
        }

        $this->stackOnMobile = match ($breakpoint) {
            'sm', 'md', 'lg', 'xl' => $breakpoint,
            default => throw new InvalidArgumentException(
                "Invalid TableRepeater stackOnMobile breakpoint [{$breakpoint}]. Expected one of: ".implode(', ', self::ALLOWED_BREAKPOINTS).'.',
            ),
        };

        return $this;
    }

    /**
     * @return 'sm'|'md'|'lg'|'xl'|null
     */
    public function getStackOnMobile(): ?string
    {
        return $this->stackOnMobile;
    }

    /**
     * @return array<string, mixed>
     */
    protected function containerProps(): array
    {
        return [
            ...parent::containerProps(),
            'stackOnMobile' => $this->stackOnMobile,
        ];
    }
}
