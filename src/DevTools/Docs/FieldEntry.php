<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Docs;

final readonly class FieldEntry
{
    public function __construct(
        public string $path,
        public string $label,
        public string $component,
        public string $typeCast,
        public string $required,
        public string $rules,
        public string $conditions,
        public string $options,
        public string $pii,
        public string $encrypted,
        public string $redactedSensitive,
        public string $autosaveDrafts,
        public string $retention,
        public string $visibilityPolicy,
        public string $editPolicy,
        public string $feature,
        public string $notes,
        public bool $untranslated = false,
    ) {}

    /**
     * @return array<string, string|bool>
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'label' => $this->label,
            'component' => $this->component,
            'typeCast' => $this->typeCast,
            'required' => $this->required,
            'rules' => $this->rules,
            'conditions' => $this->conditions,
            'options' => $this->options,
            'pii' => $this->pii,
            'encrypted' => $this->encrypted,
            'redactedSensitive' => $this->redactedSensitive,
            'autosaveDrafts' => $this->autosaveDrafts,
            'retention' => $this->retention,
            'visibilityPolicy' => $this->visibilityPolicy,
            'editPolicy' => $this->editPolicy,
            'feature' => $this->feature,
            'notes' => $this->notes,
            'untranslated' => $this->untranslated,
        ];
    }
}
