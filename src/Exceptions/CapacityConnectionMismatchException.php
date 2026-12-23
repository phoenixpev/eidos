<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class CapacityConnectionMismatchException extends FormBuilderException
{
    public const ERROR_CODE = 'capacity_connection_mismatch';

    public const STATUS_CODE = 500;

    public function __construct(
        string $capacityConnection,
        string $transactionConnection,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            message: "Capacity store connection [{$capacityConnection}] must match transaction connection [{$transactionConnection}].",
            errorCode: self::ERROR_CODE,
            statusCode: self::STATUS_CODE,
            context: [
                'capacity_connection' => $capacityConnection,
                'transaction_connection' => $transactionConnection,
            ],
            previous: $previous,
        );
    }
}
