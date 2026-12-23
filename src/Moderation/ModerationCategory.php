<?php

declare(strict_types=1);

namespace Eidos\Forms\Moderation;

enum ModerationCategory: string
{
    case Profanity = 'profanity';
    case Pii = 'pii';
    case Toxicity = 'toxicity';
    case Harassment = 'harassment';
    case Hate = 'hate';
    case SelfHarm = 'self_harm';
    case Sexual = 'sexual';
    case Violence = 'violence';
    case Spam = 'spam';
    case Custom = 'custom';
}
