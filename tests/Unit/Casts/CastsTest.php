<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Casts\CarbonImmutableCast;
use Eidos\Forms\Casts\EnumCast;
use Eidos\Forms\Casts\MoneyCast;
use Eidos\Forms\Tests\Fixtures\Enums\ProjectStatus;

it('converts minor units with MoneyCast across numeric, string, empty, and invalid values', function (): void {
    $cast = new MoneyCast(decimals: 2);
    expect($cast->toFrontend(12345))->toBe(123.45);
    expect($cast->toFrontend(0))->toBe(0.0);
    expect($cast->toFrontend(null))->toBeNull();
    expect($cast->toFrontend(''))->toBeNull();
    expect($cast->toFrontend('invalid'))->toBeNull();

    expect($cast->fromFrontend(123.45))->toBe(12345);
    expect($cast->fromFrontend('1,234.56'))->toBe(123456);
    expect($cast->fromFrontend(0))->toBe(0);
    expect($cast->fromFrontend(null))->toBeNull();
    expect($cast->fromFrontend(''))->toBeNull();
    expect($cast->fromFrontend('not-money'))->toBeNull();

    $stringCast = new MoneyCast(decimals: 3, asString: true);
    expect($stringCast->toFrontend(1500))->toBe('1.500');
    expect($stringCast->fromFrontend('1.500'))->toBe(1500);

    expect(static fn () => new MoneyCast(decimals: -1))
        ->toThrow(InvalidArgumentException::class);
});

it('converts dates and timestamps with CarbonImmutableCast including timezone handling', function (): void {
    $dateCast = new CarbonImmutableCast('Y-m-d');
    $date = CarbonImmutable::parse('2026-12-20 14:30:00', 'UTC');

    expect($dateCast->toFrontend($date))->toBe('2026-12-20');
    expect($dateCast->toFrontend('2026-12-20'))->toBe('2026-12-20');
    expect($dateCast->toFrontend(null))->toBeNull();
    expect($dateCast->toFrontend(''))->toBeNull();
    expect($dateCast->toFrontend('not-a-date'))->toBeNull();

    $parsed = $dateCast->fromFrontend('2026-12-20');
    expect($parsed)->toBeInstanceOf(CarbonImmutable::class);
    expect($parsed?->format('Y-m-d'))->toBe('2026-12-20');
    expect($dateCast->fromFrontend($date))->toBe($date);
    expect($dateCast->fromFrontend(null))->toBeNull();
    expect($dateCast->fromFrontend('invalid-date'))->toBeNull();

    $tzCast = new CarbonImmutableCast('Y-m-d H:i', 'America/New_York');
    expect($tzCast->toFrontend(CarbonImmutable::parse('2026-12-20 17:00:00', 'UTC')))
        ->toBe('2026-12-20 12:00');
});

it('converts backed enums with EnumCast and rejects non-backed classes', function (): void {
    $cast = new EnumCast(ProjectStatus::class);

    expect($cast->toFrontend(ProjectStatus::Active))->toBe('active');
    expect($cast->toFrontend('draft'))->toBe('draft');
    expect($cast->toFrontend('unknown'))->toBeNull();
    expect($cast->toFrontend(null))->toBeNull();

    expect($cast->fromFrontend('archived'))->toBe(ProjectStatus::Archived);
    expect($cast->fromFrontend(ProjectStatus::Active))->toBe(ProjectStatus::Active);
    expect($cast->fromFrontend('nonexistent'))->toBeNull();
    expect($cast->fromFrontend(null))->toBeNull();
    expect($cast->fromFrontend(['bad']))->toBeNull();

    expect(static fn () => new EnumCast(stdClass::class))
        ->toThrow(InvalidArgumentException::class);
});
