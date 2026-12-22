<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

enum QuizOutcome: string
{
    case Correct = 'correct';
    case Incorrect = 'incorrect';
    case Partial = 'partial';
    case Unanswered = 'unanswered';
}
