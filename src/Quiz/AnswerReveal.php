<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

enum AnswerReveal: string
{
    case Never = 'never';
    case AfterCheck = 'after_check';
    case AfterSubmit = 'after_submit';
    case AfterPass = 'after_pass';
    case AfterAttemptsExhausted = 'after_attempts_exhausted';
    case AfterClose = 'after_close';
}
