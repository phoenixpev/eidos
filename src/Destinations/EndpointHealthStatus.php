<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

enum EndpointHealthStatus: string
{
    case Healthy = 'healthy';
    case Degraded = 'degraded';
    case CircuitOpen = 'circuit_open';
    case Disabled = 'disabled';
}
