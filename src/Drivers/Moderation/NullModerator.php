<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Moderation;

use Eidos\Forms\Contracts\ModeratorContract;
use Eidos\Forms\Moderation\ModerationInput;
use Eidos\Forms\Moderation\ModerationResult;

final class NullModerator implements ModeratorContract
{
    public function name(): string
    {
        return 'null';
    }

    public function isRemote(): bool
    {
        return false;
    }

    public function moderate(ModerationInput $input): ModerationResult
    {
        return ModerationResult::clean();
    }
}
