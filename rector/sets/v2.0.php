<?php

declare(strict_types=1);

use Eidos\Forms\Rector\UpgradeManifest;

return static function (object $rectorConfig): void {
    $renameClassRector = 'Rector\\Renaming\\Rector\\Name\\RenameClassRector';
    $renameMethodRector = 'Rector\\Renaming\\Rector\\MethodCall\\RenameMethodRector';
    $methodCallRename = 'Rector\\Renaming\\ValueObject\\MethodCallRename';

    $manifest = UpgradeManifest::load('2.0');

    if (class_exists($renameClassRector) && $manifest['renamed_classes'] !== [] && method_exists($rectorConfig, 'ruleWithConfiguration')) {
        $rectorConfig->ruleWithConfiguration($renameClassRector, $manifest['renamed_classes']);
    }

    if (class_exists($renameMethodRector) && class_exists($methodCallRename) && $manifest['renamed_methods'] !== [] && method_exists($rectorConfig, 'ruleWithConfiguration')) {
        $renames = array_map(
            static fn (array $entry): object => new $methodCallRename($entry[0], $entry[1], $entry[2]),
            $manifest['renamed_methods'],
        );
        $rectorConfig->ruleWithConfiguration($renameMethodRector, $renames);
    }

    if (class_exists('Rector\\Rector\\AbstractRector') && method_exists($rectorConfig, 'rule')) {
        require_once __DIR__.'/../rules/SpamProtectionToBotDetectionRector.php';
        $rectorConfig->rule('SpamProtectionToBotDetectionRector');

        if ($manifest['config_keys'] !== [] && method_exists($rectorConfig, 'ruleWithConfiguration')) {
            require_once __DIR__.'/../rules/FormBuilderConfigKeyRenameRector.php';
            $rectorConfig->ruleWithConfiguration('FormBuilderConfigKeyRenameRector', $manifest['config_keys']);
        }
    }
};
