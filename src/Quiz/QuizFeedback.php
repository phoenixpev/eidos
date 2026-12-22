<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

enum QuizFeedback: string
{
    case Immediate = 'immediate';
    case AfterSubmit = 'after_submit';
    case None = 'none';
}
