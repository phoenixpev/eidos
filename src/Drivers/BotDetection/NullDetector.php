<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\BotDetection;

use Eidos\Forms\BotDetection\BotClientDescriptor;
use Eidos\Forms\BotDetection\BotDetectionContext;
use Eidos\Forms\BotDetection\BotVerdict;
use Eidos\Forms\BotDetection\BotVerificationRequest;
use Eidos\Forms\Contracts\BotDetectorContract;

final class NullDetector implements BotDetectorContract
{
    public function __construct(
        private readonly string $name = 'null',
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function driver(): string
    {
        return 'null';
    }

    public function isLocal(): bool
    {
        return true;
    }

    public function clientDescriptor(BotDetectionContext $context): ?BotClientDescriptor
    {
        return null;
    }

    public function verify(BotVerificationRequest $request, BotDetectionContext $context): BotVerdict
    {
        return BotVerdict::pass($this->name, 'null', reasons: ['null.disabled']);
    }
}
