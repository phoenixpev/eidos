<?php

declare(strict_types=1);

use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\Contracts\BotDetectorContract;
use Eidos\Forms\Contracts\SpamDriverContract;
use Eidos\Forms\Drivers\BotDetection\BotDetectionManager;
use Eidos\Forms\Drivers\Spam\SpamManager;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Security\SpamGuard;

return [
    'renamed_classes' => [
        SpamManager::class => BotDetectionManager::class,
        SpamDriverContract::class => BotDetectorContract::class,
        SpamGuard::class => BotDetectionGuard::class,
    ],
    'renamed_methods' => [
        [FormConfig::class, 'spamProtection', 'botDetection'],
    ],
    'config_keys' => [],
    'manual' => [
        [
            'change' => 'FormConfig::spamProtection(array|string) -> FormConfig::botDetection(BotDetectionStack|Closure)',
            'reason' => 'botDetection() takes a typed BotDetectionStack or configurator Closure instead of raw driver name arrays; review arguments after renaming.',
        ],
        [
            'change' => 'Legacy Eidos\\Forms\\Drivers\\Spam\\* concrete drivers and SpamConfig/SpamVerificationResult',
            'reason' => 'Migrate custom spam driver configs to config/form-builder.php bot_detection.* and Eidos\\Forms\\Drivers\\BotDetection\\* detectors.',
        ],
    ],
];
