<?php

declare(strict_types=1);

namespace Eidos\Forms\Access;

final readonly class ImportReport
{
    /**
     * @param  list<array{row: int, errors: list<string>}>  $invalid
     */
    public function __construct(
        public int $created,
        public int $skippedDuplicates,
        public array $invalid = [],
    ) {}

    /**
     * @return array{
     *     created: int,
     *     skippedDuplicates: int,
     *     invalid: list<array{row: int, errors: list<string>}>,
     * }
     */
    public function toArray(): array
    {
        return [
            'created' => $this->created,
            'skippedDuplicates' => $this->skippedDuplicates,
            'invalid' => $this->invalid,
        ];
    }
}
