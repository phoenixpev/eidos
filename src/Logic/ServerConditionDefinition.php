<?php

declare(strict_types=1);

namespace Eidos\Forms\Logic;

use Closure;
use Eidos\Forms\Contracts\ServerConditionContract;
use stdClass;

final readonly class ServerConditionDefinition
{
    /**
     * @param  Closure(ServerConditionContext): bool|class-string<ServerConditionContract>|ServerConditionContract  $handler
     * @param  list<string>  $dependsOn
     */
    public function __construct(
        public string $key,
        public Closure|string|ServerConditionContract $handler,
        public array $dependsOn = [],
        public int $debounceMs = 300,
        public ServerConditionPending $pending = ServerConditionPending::KeepLast,
        public ?int $cacheFor = null,
        public ?string $scope = null,
        public ?string $targetPath = null,
    ) {}

    /**
     * @param  array<string, bool>  $values
     * @return array{dependsOn: list<string>, debounceMs: int, pending: string, scope: string|null, value?: bool, values?: array<string, bool>|stdClass}
     */
    public function toSchemaArray(?bool $value = null, array $values = []): array
    {
        $spec = [
            'dependsOn' => $this->dependsOn,
            'debounceMs' => max(0, $this->debounceMs),
            'pending' => $this->pending->value,
            'scope' => $this->scope,
        ];

        if ($this->scope !== null) {
            $spec['values'] = $values === [] ? new stdClass : $values;
        } else {
            $spec['value'] = $value ?? false;
        }

        return $spec;
    }
}
