<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows;

final readonly class TransitionContext
{
    /**
     * @param  list<array{path: string, body: string, flag: 'comment'|'changes_requested'}>  $fieldComments
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public ?string $comment = null,
        public array $fieldComments = [],
        public array $meta = [],
        public bool $force = false,
        public ?string $targetStage = null,
        public ?string $targetStatus = null,
        public ?string $skipApproverType = null,
        public ?string $skipApproverId = null,
    ) {}
}
