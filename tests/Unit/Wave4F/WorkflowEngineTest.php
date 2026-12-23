<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Workflows\Actor;
use Eidos\Forms\Workflows\Quorum;
use Eidos\Forms\Workflows\SubmissionWorkflow;
use Eidos\Forms\Workflows\WorkflowConfigurationException;
use Eidos\Forms\Workflows\WorkflowEngine;
use Eidos\Forms\Workflows\WorkflowException;

it('computes Quorum requirements for any, all, and atLeast modes and rejects invalid counts', function (): void {
    expect(Quorum::any()->requiresEnumerable())->toBeFalse()
        ->and(Quorum::any()->requiredFor(0))->toBe(1)
        ->and(Quorum::any()->requiredFor(5))->toBe(1);

    expect(Quorum::all()->requiresEnumerable())->toBeTrue()
        ->and(Quorum::all()->requiredFor(0))->toBe(1)
        ->and(Quorum::all()->requiredFor(4))->toBe(4);

    expect(Quorum::atLeast(2)->requiresEnumerable())->toBeTrue()
        ->and(Quorum::atLeast(2)->requiredFor(5))->toBe(2)
        ->and(Quorum::atLeast(3)->requiredFor(2))->toBe(3);

    expect(static fn () => Quorum::atLeast(0))->toThrow(InvalidArgumentException::class);
    expect(static fn () => Quorum::atLeast(-2))->toThrow(InvalidArgumentException::class);
});

it('builds the default SubmissionWorkflow with expected states, terminal flags, and transition rules', function (): void {
    $workflow = SubmissionWorkflow::default();

    expect($workflow->name())->toBe('default')
        ->and($workflow->initialState())->toBe('submitted')
        ->and($workflow->isTerminal('approved'))->toBeTrue()
        ->and($workflow->isTerminal('rejected'))->toBeTrue()
        ->and($workflow->isTerminal('withdrawn'))->toBeTrue()
        ->and($workflow->isTerminal('in_review'))->toBeFalse()
        ->and($workflow->allowsSelfApproval())->toBeFalse()
        ->and($workflow->resumeAtMode())->toBe('current');

    $reject = $workflow->findTransition('reject');
    expect($reject)->not->toBeNull()
        ->and($reject->by)->toBe(Actor::Approver)
        ->and($reject->requiresComment)->toBeTrue()
        ->and($reject->allowsFieldComments)->toBeTrue();

    $reopen = $workflow->findTransition('reopen');
    expect($reopen)->not->toBeNull()
        ->and($reopen->forceOnly)->toBeTrue()
        ->and($reopen->requiresComment)->toBeTrue();
});

it('rejects invalid SubmissionWorkflow configurations', function (): void {
    expect(static fn () => SubmissionWorkflow::make('   '))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => SubmissionWorkflow::make('bad-init')->states(['a' => 'A'], initial: 'missing'))
        ->toThrow(WorkflowConfigurationException::class);

    expect(static fn () => SubmissionWorkflow::make('bad-from')->transition('go', from: []))
        ->toThrow(WorkflowConfigurationException::class);

    expect(static fn () => SubmissionWorkflow::default()->resumeAt('middle'))
        ->toThrow(InvalidArgumentException::class);
});

it('parses workflow intervals and exposes accurate WorkflowException error codes and HTTP statuses', function (): void {
    expect(WorkflowEngine::parseInterval(null))->toBeNull()
        ->and(WorkflowEngine::parseInterval('   '))->toBeNull();

    $interval = WorkflowEngine::parseInterval('7 days');
    expect($interval)->toBeInstanceOf(CarbonInterval::class)
        ->and($interval->d)->toBe(7);

    $existing = CarbonInterval::hours(12);
    expect(WorkflowEngine::parseInterval($existing))->toBe($existing);

    expect(WorkflowException::selfApprovalForbidden()->errorCode)->toBe(FormErrorCode::SelfApprovalForbidden->value)
        ->and(WorkflowException::selfApprovalForbidden()->statusCode)->toBe(422)
        ->and(WorkflowException::alreadyDecided('legal', 2)->errorCode)->toBe(FormErrorCode::AlreadyDecided->value)
        ->and(WorkflowException::alreadyDecided('legal', 2)->statusCode)->toBe(422)
        ->and(WorkflowException::commentRequired('reject')->errorCode)->toBe(FormErrorCode::CommentRequired->value)
        ->and(WorkflowException::commentRequired('reject')->statusCode)->toBe(422)
        ->and(WorkflowException::forbidden()->statusCode)->toBe(403)
        ->and(WorkflowException::submissionLocked()->statusCode)->toBe(409);
});
