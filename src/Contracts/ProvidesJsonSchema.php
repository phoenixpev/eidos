<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface ProvidesJsonSchema
{
    /**
     * Return a Draft 2020-12 JSON Schema property fragment describing this field's value shape.
     *
     * @return array<string, mixed>
     */
    public function toJsonSchemaProperty(): array;
}
