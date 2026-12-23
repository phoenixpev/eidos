<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Moderation\ModerationInput;
use Eidos\Forms\Moderation\ModerationResult;

interface ModeratorContract
{
    public function name(): string;

    /**
     * Whether this moderator sends text over a network to an external service.
     */
    public function isRemote(): bool;

    public function moderate(ModerationInput $input): ModerationResult;
}
