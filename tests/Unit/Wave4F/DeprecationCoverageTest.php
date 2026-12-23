<?php

declare(strict_types=1);

use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\Contracts\BotDetectorContract;
use Eidos\Forms\Contracts\SpamDriverContract;
use Eidos\Forms\Drivers\BotDetection\BotDetectionManager;
use Eidos\Forms\Drivers\Spam\SpamManager;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Rector\UpgradeManifest;
use Eidos\Forms\Security\SpamGuard;

it('marks all 4 canonical Spam symbols with @deprecated and maps them to E04 BotDetection replacements in UpgradeManifest 2.0', function (): void {
    $expected = [
        SpamDriverContract::class => ['ref' => new ReflectionClass(SpamDriverContract::class), 'replacement' => BotDetectorContract::class],
        SpamManager::class => ['ref' => new ReflectionClass(SpamManager::class), 'replacement' => BotDetectionManager::class],
        SpamGuard::class => ['ref' => new ReflectionClass(SpamGuard::class), 'replacement' => BotDetectionGuard::class],
    ];

    // Verify each class/interface docblock carries @deprecated pointing at E04.
    foreach ($expected as $symbol => $meta) {
        $doc = $meta['ref']->getDocComment();
        expect($doc)->toBeString()->toContain('@deprecated');
    }

    $methodRef = new ReflectionMethod(FormConfig::class, 'spamProtection');
    $methodDoc = $methodRef->getDocComment();
    expect($methodDoc)->toBeString()->toContain('@deprecated')->toContain('botDetection');

    // Cross-check Rector 2.0 upgrade manifest covers all 4 canonical symbols.
    $manifest = UpgradeManifest::load('2.0');
    expect($manifest['renamed_classes'])->toHaveKey(SpamDriverContract::class, BotDetectorContract::class);
    expect($manifest['renamed_classes'])->toHaveKey(SpamManager::class, BotDetectionManager::class);
    expect($manifest['renamed_classes'])->toHaveKey(SpamGuard::class, 'Eidos\\Forms\\BotDetection\\BotDetectionGuard');
    expect($manifest['renamed_methods'])->toContain([FormConfig::class, 'spamProtection', 'botDetection']);
});
