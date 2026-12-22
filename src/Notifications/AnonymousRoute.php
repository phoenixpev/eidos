<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

final readonly class AnonymousRoute
{
    public function __construct(
        public string $channel,
        public string $route,
        public ?string $name = null,
        public ?string $routeKey = null,
        public bool $isAnswerRecipient = false,
    ) {}
}
