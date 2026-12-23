<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows;

use Closure;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;

final readonly class WorkflowTransition
{
    /**
     * @param  list<string>  $from
     * @param  'primary'|'secondary'|'danger'|'outline'  $variant
     * @param  array{title: string, description?: string, confirmLabel: string}|null  $confirm
     * @param  (Closure(FormSubmission, ?Authenticatable, TransitionContext): (bool|string))|null  $guard
     * @param  class-string|null  $event
     */
    public function __construct(
        public string $name,
        public string $label,
        public array $from,
        public ?string $to = null,
        public Actor $by = Actor::Reviewer,
        public ?string $ability = null,
        public bool $requiresComment = false,
        public bool $allowsFieldComments = false,
        public string $variant = 'secondary',
        public ?array $confirm = null,
        public ?Closure $guard = null,
        public ?string $event = null,
        public bool $forceOnly = false,
        public bool $systemOnly = false,
    ) {}

    /**
     * @return array{
     *     name: string,
     *     label: string,
     *     variant: 'primary'|'secondary'|'danger'|'outline',
     *     requiresComment: bool,
     *     allowsFieldComments: bool,
     *     confirm?: array{title: string, description?: string, confirmLabel: string},
     * }
     */
    public function toOptionArray(): array
    {
        $option = [
            'name' => $this->name,
            'label' => $this->label,
            'variant' => $this->variant,
            'requiresComment' => $this->requiresComment,
            'allowsFieldComments' => $this->allowsFieldComments,
        ];

        if ($this->confirm !== null) {
            $option['confirm'] = $this->confirm;
        }

        return $option;
    }
}
