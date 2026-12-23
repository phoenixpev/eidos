<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Diff;

final readonly class Recommendation
{
    /**
     * @param  'alias_from'|'bump_version'|'migrate_draft'|'regenerate_snapshot'|'add_test'  $kind
     */
    public function __construct(
        public string $kind,
        public string $snippet,
        public ?string $message = null,
    ) {}

    /**
     * @return array{kind: string, snippet: string, message?: string}
     */
    public function toArray(): array
    {
        $data = [
            'kind' => $this->kind,
            'snippet' => $this->snippet,
        ];

        if ($this->message !== null && $this->message !== '') {
            $data['message'] = $this->message;
        }

        return $data;
    }
}
