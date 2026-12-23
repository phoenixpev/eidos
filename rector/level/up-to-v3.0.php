<?php

declare(strict_types=1);

return static function (object $rectorConfig): void {
    $v2 = require __DIR__.'/../sets/v2.0.php';
    $v2($rectorConfig);

    $v3 = require __DIR__.'/../sets/v3.0.php';
    $v3($rectorConfig);
};
