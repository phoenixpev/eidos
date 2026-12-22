<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz;

enum RankingScoring: string
{
    case ExactOrder = 'exact_order';
    case PerPosition = 'per_position';
}
