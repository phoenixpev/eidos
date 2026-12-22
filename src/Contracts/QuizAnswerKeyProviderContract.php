<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Quiz\QuestionKey;
use Eidos\Forms\Quiz\QuizContext;

interface QuizAnswerKeyProviderContract
{
    /**
     * @return array<string, QuestionKey> Field path => answer key/points/feedback
     */
    public function keys(QuizContext $context): array;
}
