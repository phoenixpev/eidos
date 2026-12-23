<?php

declare(strict_types=1);

return static function (object $rectorConfig): void {
    $v2 = require __DIR__.'/../sets/v2.0.php';
    $v2($rectorConfig);
};
