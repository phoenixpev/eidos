<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Telemetry;

use Eidos\Forms\Contracts\TelemetryDriverContract;
use Illuminate\Support\Manager;

final class TelemetryManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.telemetry.driver', 'null');

        return is_string($driver) && $driver !== '' ? $driver : 'null';
    }

    public function createNullDriver(): TelemetryDriverContract
    {
        return new NullTelemetryDriver;
    }

    public function createDatabaseDriver(): TelemetryDriverContract
    {
        $resolver = $this->container->make('db');

        $table = $this->config->get('form-builder.telemetry.table', 'form_telemetry');
        $tableName = is_string($table) && $table !== '' ? $table : 'form_telemetry';

        return new DatabaseTelemetryDriver(
            connections: $resolver,
            table: $tableName,
        );
    }
}
