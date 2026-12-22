<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Quiz\Grade;
use Eidos\Forms\Quiz\QuestionContext;

interface QuestionGraderContract
{
    public function grade(mixed $answer, QuestionContext $context): Grade;
}
