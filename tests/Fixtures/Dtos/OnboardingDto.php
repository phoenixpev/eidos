<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Dtos;

final readonly class OnboardingDto
{
    /**
     * @param  list<string>  $interests
     */
    public function __construct(
        public string $full_name,
        public string $email,
        public string $plan = 'starter',
        public array $interests = [],
    ) {}
}
