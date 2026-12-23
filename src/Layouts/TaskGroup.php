<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Exceptions\InvalidSchemaDefinitionException;

final class TaskGroup extends AbstractContainer
{
    private function __construct(string $name, ?string $label = null)
    {
        $this->name = $name;
        $this->label = $label;
    }

    public static function make(string $name, ?string $label = null): self
    {
        return new self($name, $label);
    }

    public function getComponent(): string
    {
        return 'task_group';
    }

    /**
     * @param  list<Task>  $tasks
     */
    public function tasks(array $tasks): static
    {
        foreach ($tasks as $task) {
            if (! $task instanceof Task) {
                throw new InvalidSchemaDefinitionException("TaskGroup [{$this->name}] may contain only Task instances.");
            }
        }

        $this->children = array_values($tasks);

        return $this;
    }

    /**
     * @param  list<NodeContract>  $children
     */
    public function schema(array $children): static
    {
        foreach ($children as $child) {
            if (! $child instanceof Task) {
                throw new InvalidSchemaDefinitionException("TaskGroup [{$this->name}] cannot hold fields directly; use tasks([Task::make(...)]).");
            }
        }

        $this->children = array_values($children);

        return $this;
    }

    /**
     * @return list<Task>
     */
    public function getTasks(): array
    {
        $tasks = [];
        foreach ($this->children as $child) {
            if ($child instanceof Task) {
                $tasks[] = $child;
            }
        }

        return $tasks;
    }
}
