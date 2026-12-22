<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

enum QuizResultView: string
{
    case ScoreOnly = 'score_only';
    case Summary = 'summary';
    case Detailed = 'detailed';
}
