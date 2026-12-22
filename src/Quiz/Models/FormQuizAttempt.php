<?php

declare(strict_types=1);

namespace Eidos\Forms\Quiz\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\ScopeHash;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string $form_class
 * @property int $form_version
 * @property string $schema_hash
 * @property string|null $respondent_type
 * @property string|null $respondent_id
 * @property string $respondent_key
 * @property int $attempt_number
 * @property int $seed
 * @property list<string> $drawn_questions
 * @property array<string, array{answer: mixed, result: array<string, mixed>}>|null $locked_answers
 * @property string $status
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $graded_at
 * @property CarbonImmutable|null $deadline_at
 * @property float|null $score_raw
 * @property float|null $score_max
 * @property float|null $score_percent
 * @property bool|null $passed
 * @property array<string, array{awarded: float, max: float, outcome: string}>|null $question_results
 * @property string|null $submission_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormQuizAttempt extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_quiz_attempts';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'form_key',
        'form_class',
        'form_version',
        'schema_hash',
        'respondent_type',
        'respondent_id',
        'respondent_key',
        'attempt_number',
        'seed',
        'drawn_questions',
        'locked_answers',
        'status',
        'started_at',
        'submitted_at',
        'graded_at',
        'deadline_at',
        'score_raw',
        'score_max',
        'score_percent',
        'passed',
        'question_results',
        'submission_id',
    ];

    /** @var list<string> */
    protected $hidden = [
        'locked_answers',
    ];

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.quiz.attempts_table', self::DEFAULT_TABLE);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_TABLE;
    }

    public function getTable(): string
    {
        return self::configuredTable();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'form_version' => 'integer',
            'attempt_number' => 'integer',
            'seed' => 'integer',
            'drawn_questions' => 'array',
            'locked_answers' => 'encrypted:array',
            'started_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'graded_at' => 'immutable_datetime',
            'deadline_at' => 'immutable_datetime',
            'score_raw' => 'float',
            'score_max' => 'float',
            'score_percent' => 'float',
            'passed' => 'boolean',
            'question_results' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        self::saving(static function (self $attempt): void {
            $rawHash = $attempt->getAttributes()['scope_hash'] ?? null;
            if (
                ! is_string($rawHash)
                || $rawHash === ''
                || $attempt->isDirty(['tenant_id', 'form_key', 'respondent_key', 'attempt_number'])
            ) {
                $attempt->scope_hash = ScopeHash::make(
                    $attempt->tenant_id,
                    $attempt->form_key,
                    $attempt->respondent_key,
                    (string) $attempt->attempt_number,
                );
            }
        });
    }
}
