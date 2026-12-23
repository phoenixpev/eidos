<?php

declare(strict_types=1);

return static function (object $rectorConfig): void {
    if (class_exists('Rector\\Rector\\AbstractRector') && method_exists($rectorConfig, 'rule')) {
        require_once __DIR__.'/../rules/StringOperatorToEnumRector.php';
        require_once __DIR__.'/../rules/ClosureCanSeeToAbilityRector.php';

        $rectorConfig->rule('StringOperatorToEnumRector');
        $rectorConfig->rule('ClosureCanSeeToAbilityRector');
    }
};
