<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Conditions\Condition;

interface BlockContract
{
    public function getType(): string;

    public function getLabel(): string;

    public function getDescription(): ?string;

    public function getIcon(): ?string;

    public function getMaxInstances(): ?int;

    public function getVisibleCondition(): ?Condition;

    /**
     * @param  array<string, mixed>  $context
     */
    public function canBeSeen(array $context = []): bool;

    /**
     * @return list<NodeContract>
     */
    public function getSchema(): array;
}
