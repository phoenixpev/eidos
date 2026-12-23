<?php

declare(strict_types=1);

use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormProfile;
use Eidos\Forms\Rector\Rules\ClosureCanSeeToAbilityRule;
use Eidos\Forms\Rector\Rules\FormBuilderConfigKeyRenameRule;
use Eidos\Forms\Rector\Rules\SpamProtectionToBotDetectionRule;
use Eidos\Forms\Rector\Rules\StringOperatorToEnumRule;
use Eidos\Forms\Rector\Set\FormBuilderLevelSetList;
use Eidos\Forms\Rector\Set\FormBuilderSetList;
use Eidos\Forms\Rector\UpgradeManifest;

it('evaluates pure Rector rule specifications accurately', function (): void {
    $closureRule = new ClosureCanSeeToAbilityRule;
    expect($closureRule->isTargetMethod('canSee'))->toBeTrue();
    expect($closureRule->isTargetMethod('canEdit'))->toBeTrue();
    expect($closureRule->isTargetMethod('visibleWhen'))->toBeFalse();

    $configRule = new FormBuilderConfigKeyRenameRule(['spam.default' => 'bot_detection.default']);
    expect($configRule->isConfigFile('/app/config/form-builder.php'))->toBeTrue();
    expect($configRule->isConfigFile('C:\\app\\config\\form-builder.php'))->toBeTrue();
    expect($configRule->isConfigFile('/app/config/app.php'))->toBeFalse();
    expect($configRule->renamedKey('spam.default'))->toBe('bot_detection.default');
    expect($configRule->renamedKey('missing.key'))->toBeNull();
    expect($configRule->renames())->toBe(['spam.default' => 'bot_detection.default']);

    $spamRule = new SpamProtectionToBotDetectionRule;
    expect($spamRule->shouldRename('spamProtection', FormConfig::class))->toBeTrue();
    expect($spamRule->shouldRename('spamProtection', FormProfile::class))->toBeTrue();
    expect($spamRule->shouldRename('spamProtection', stdClass::class))->toBeFalse();
    expect($spamRule->shouldRename('botDetection', FormConfig::class))->toBeFalse();
    expect($spamRule->targetMethodName())->toBe('botDetection');

    $opRule = new StringOperatorToEnumRule;
    expect($opRule->resolveEnumCase('equals'))->toBe(Operator::Equals);
    expect($opRule->resolveCaseName('equals'))->toBe('Equals');
    expect($opRule->resolveEnumCase('not_a_real_op'))->toBeNull();
    expect($opRule->resolveCaseName('not_a_real_op'))->toBeNull();
});

it('resolves Rector set lists and validates UpgradeManifest::load()', function (): void {
    expect(is_file(FormBuilderSetList::V2_0))->toBeTrue();
    expect(is_file(FormBuilderSetList::V3_0))->toBeTrue();
    expect(is_file(FormBuilderSetList::CODE_QUALITY))->toBeTrue();
    expect(is_file(FormBuilderLevelSetList::UP_TO_V2_0))->toBeTrue();
    expect(is_file(FormBuilderLevelSetList::UP_TO_V3_0))->toBeTrue();

    $v2 = UpgradeManifest::load('2.0');
    expect($v2['renamed_classes'])->not->toBeEmpty();
    expect($v2['renamed_methods'])->not->toBeEmpty();
    expect($v2['manual'])->not->toBeEmpty();

    $v3 = UpgradeManifest::load('3.0');
    expect($v3)->toHaveKeys(['renamed_classes', 'renamed_methods', 'config_keys', 'manual']);

    expect(static fn () => UpgradeManifest::load('../evil'))->toThrow(InvalidArgumentException::class);
    expect(static fn () => UpgradeManifest::load('99.0'))->toThrow(InvalidArgumentException::class);
});
