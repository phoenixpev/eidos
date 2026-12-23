<?php

declare(strict_types=1);

namespace Eidos\Forms\Rector\Rules;

use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormProfile;

/**
 * Pure rule specification for renaming `spamProtection()` calls on FormConfig/FormProfile
 * to `botDetection()`. Executed via rector/rules/SpamProtectionToBotDetectionRector.php
 * when optional `rector/rector` is installed.
 */
final class SpamProtectionToBotDetectionRule
{
    public const string OLD_METHOD = 'spamProtection';

    public const string NEW_METHOD = 'botDetection';

    /** @var list<class-string> */
    public const array TARGET_CLASSES = [
        FormConfig::class,
        FormProfile::class,
    ];

    public function shouldRename(string $methodName, string $callerClass): bool
    {
        if ($methodName !== self::OLD_METHOD) {
            return false;
        }

        foreach (self::TARGET_CLASSES as $target) {
            if ($callerClass === $target || is_subclass_of($callerClass, $target)) {
                return true;
            }
        }

        return false;
    }

    public function targetMethodName(): string
    {
        return self::NEW_METHOD;
    }
}
