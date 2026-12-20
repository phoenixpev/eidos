<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface ContainerContract extends NodeContract
{
    /**
     * @return list<NodeContract>
     */
    public function getChildren(): array;

    public function getPrefix(): ?string;

    public function getRelationship(): ?string;
}
