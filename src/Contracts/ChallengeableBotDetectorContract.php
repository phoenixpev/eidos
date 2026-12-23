<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\BotDetection\BotClientDescriptor;
use Eidos\Forms\BotDetection\BotDetectionContext;

interface ChallengeableBotDetectorContract extends BotDetectorContract
{
    /**
     * Descriptor for rendering an interactive step-up challenge.
     */
    public function challengeDescriptor(BotDetectionContext $context): BotClientDescriptor;
}
