<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Diff;

final readonly class FormDiff
{
    /**
     * @param  'unchanged'|'changed'|'added'|'removed'|'missing_snapshot'  $status
     * @param  list<SchemaChange>  $changes
     */
    public function __construct(
        public string $formKey,
        public string $formClass,
        public string $variant,
        public string $file,
        public ?int $previousVersion,
        public ?int $currentVersion,
        public string $status,
        public array $changes,
    ) {}

    public function unhandledBreakingCount(): int
    {
        $count = 0;
        foreach ($this->changes as $change) {
            if ($change->severity === ChangeSeverity::Breaking && ! $change->handled) {
                $count++;
            }
        }

        return $count;
    }

    public function breakingCount(): int
    {
        $count = 0;
        foreach ($this->changes as $change) {
            if ($change->severity === ChangeSeverity::Breaking) {
                $count++;
            }
        }

        return $count;
    }

    public function warningCount(): int
    {
        $count = 0;
        foreach ($this->changes as $change) {
            if ($change->severity === ChangeSeverity::Warning) {
                $count++;
            }
        }

        return $count;
    }

    public function infoCount(): int
    {
        $count = 0;
        foreach ($this->changes as $change) {
            if ($change->severity === ChangeSeverity::Info) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array{
     *     formKey: string,
     *     formClass: string,
     *     variant: string,
     *     file: string,
     *     previousVersion: int|null,
     *     currentVersion: int|null,
     *     status: string,
     *     changes: list<array<string, mixed>>,
     * }
     */
    public function toArray(): array
    {
        return [
            'formKey' => $this->formKey,
            'formClass' => $this->formClass,
            'variant' => $this->variant,
            'file' => $this->file,
            'previousVersion' => $this->previousVersion,
            'currentVersion' => $this->currentVersion,
            'status' => $this->status,
            'changes' => array_map(
                static fn (SchemaChange $c): array => $c->toArray(),
                $this->changes,
            ),
        ];
    }
}
