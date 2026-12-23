<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Docs;

use Eidos\Forms\Support\Graph\DependencyGraph;

final readonly class FormDictionary
{
    /**
     * @param  list<string>  $middleware
     * @param  list<FieldEntry>  $fields
     * @param  array<string, string>  $computedVariables
     */
    public function __construct(
        public string $formKey,
        public string $formClass,
        public int $version,
        public string $schemaHash,
        public string $mode,
        public array $middleware,
        public ?string $profile,
        public array $fields,
        public array $computedVariables,
        public DependencyGraph $graph,
        public ?string $error = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'formKey' => $this->formKey,
            'formClass' => $this->formClass,
            'version' => $this->version,
            'schemaHash' => $this->schemaHash,
            'mode' => $this->mode,
            'middleware' => $this->middleware,
            'profile' => $this->profile,
            'fields' => array_map(static fn (FieldEntry $f): array => $f->toArray(), $this->fields),
            'computedVariables' => $this->computedVariables,
            'graph' => $this->graph->toArray(),
            'error' => $this->error,
        ];
    }
}
