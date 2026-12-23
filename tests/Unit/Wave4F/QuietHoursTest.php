<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Reminders\QuietHours;

it('evaluates same-day, empty, and overnight wraparound quiet hours accurately', function (): void {
    $sameDay = QuietHours::make('12:00', '14:00');
    expect($sameDay->isEmpty())->toBeFalse()
        ->and($sameDay->wrapsMidnight())->toBeFalse()
        ->and($sameDay->isQuietAt(CarbonImmutable::parse('2026-12-21 11:59:00 UTC')))->toBeFalse()
        ->and($sameDay->isQuietAt(CarbonImmutable::parse('2026-12-21 12:00:00 UTC')))->toBeTrue()
        ->and($sameDay->isQuietAt(CarbonImmutable::parse('2026-12-21 13:59:00 UTC')))->toBeTrue()
        ->and($sameDay->isQuietAt(CarbonImmutable::parse('2026-12-21 14:00:00 UTC')))->toBeFalse();

    $empty = QuietHours::make('09:00', '09:00');
    expect($empty->isEmpty())->toBeTrue()
        ->and($empty->isQuietAt(CarbonImmutable::parse('2026-12-21 09:00:00 UTC')))->toBeFalse();

    $overnight = QuietHours::make('22:00', '08:00');
    expect($overnight->wrapsMidnight())->toBeTrue()
        ->and($overnight->isQuietAt(CarbonImmutable::parse('2026-12-21 21:59:00 UTC')))->toBeFalse()
        ->and($overnight->isQuietAt(CarbonImmutable::parse('2026-12-21 22:00:00 UTC')))->toBeTrue()
        ->and($overnight->isQuietAt(CarbonImmutable::parse('2026-12-22 03:30:00 UTC')))->toBeTrue()
        ->and($overnight->isQuietAt(CarbonImmutable::parse('2026-12-22 07:59:00 UTC')))->toBeTrue()
        ->and($overnight->isQuietAt(CarbonImmutable::parse('2026-12-22 08:00:00 UTC')))->toBeFalse();

    expect($overnight->nextAllowedAt(CarbonImmutable::parse('2026-12-21 23:15:00 UTC'))->toIso8601ZuluString())
        ->toBe('2026-12-22T08:00:00Z');
    expect($overnight->nextAllowedAt(CarbonImmutable::parse('2026-12-22 05:00:00 UTC'))->toIso8601ZuluString())
        ->toBe('2026-12-22T08:00:00Z');
    expect($overnight->nextAllowedAt(CarbonImmutable::parse('2026-12-22 10:30:00 UTC'))->toIso8601ZuluString())
        ->toBe('2026-12-22T10:30:00Z');
});

it('handles DST spring-forward and fall-back transitions without returning a quiet instant', function (): void {
    // America/New_York spring-forward: 2026-03-08 02:00 EST jumps directly to 03:00 EDT.
    $springWindow = QuietHours::make('22:00', '02:30');
    $beforeJumpUtc = CarbonImmutable::parse('2026-03-08 04:00:00 UTC'); // 23:00 EST on Mar 7
    expect($springWindow->isQuietAt($beforeJumpUtc, 'America/New_York'))->toBeTrue();

    $nextSpring = $springWindow->nextAllowedAt($beforeJumpUtc, 'America/New_York');
    expect($nextSpring->getTimezone()->getName())->toBe('UTC')
        ->and($springWindow->isQuietAt($nextSpring, 'America/New_York'))->toBeFalse()
        ->and($nextSpring->greaterThan($beforeJumpUtc))->toBeTrue();

    // Standard overnight window across spring-forward (22:00 EST -> 08:00 EDT = 12:00 UTC).
    $overnight = QuietHours::make('22:00', '08:00');
    $afterSpring = $overnight->nextAllowedAt($beforeJumpUtc, 'America/New_York');
    expect($afterSpring->toIso8601ZuluString())->toBe('2026-03-08T12:00:00Z');

    // America/New_York fall-back: 2026-11-01 02:00 EDT falls back to 01:00 EST (08:00 EST = 13:00 UTC).
    $fallBackUtc = CarbonImmutable::parse('2026-11-01 03:30:00 UTC'); // 23:30 EDT on Oct 31
    expect($overnight->isQuietAt($fallBackUtc, 'America/New_York'))->toBeTrue();
    $afterFall = $overnight->nextAllowedAt($fallBackUtc, 'America/New_York');
    expect($afterFall->toIso8601ZuluString())->toBe('2026-11-01T13:00:00Z')
        ->and($overnight->isQuietAt($afterFall, 'America/New_York'))->toBeFalse();
});

it('validates HH:MM format, parses config safely, and falls back unknown timezones to UTC', function (): void {
    expect(QuietHours::fromConfig([]))->toBeNull()
        ->and(QuietHours::fromConfig(['from' => '22:00']))->toBeNull()
        ->and(QuietHours::fromConfig(['from' => '22:00', 'to' => '07:00'])?->toArray())
        ->toBe(['from' => '22:00', 'to' => '07:00']);

    $window = QuietHours::make('22:00', '08:00');
    expect($window->isQuietAt(CarbonImmutable::parse('2026-12-21 23:00:00 UTC'), 'Mars/Olympus_Mons'))->toBeTrue();

    expect(static fn () => QuietHours::make('24:00', '08:00'))->toThrow(InvalidArgumentException::class);
    expect(static fn () => QuietHours::make('9:00', '17:00'))->toThrow(InvalidArgumentException::class);
    expect(static fn () => QuietHours::make('12:60', '14:00'))->toThrow(InvalidArgumentException::class);
});
