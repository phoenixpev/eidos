<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\SchemaDriverContract;
use Eidos\Forms\Drivers\Schema\DatabaseSchemaDriver;
use Eidos\Forms\Drivers\Schema\SchemaManager;
use Eidos\Forms\Forms\AbstractForm;

final class SchemaDefinitionResolver
{
    public function __construct(
        private readonly SchemaManager $schemaManager,
    ) {}

    /**
     * Resolve schema nodes and cache fingerprint via the active or overridden schema driver.
     *
     * @return array{
     *     nodes: list<NodeContract>,
     *     driverFingerprint: string,
     *     driver: string,
     *     schemaHash: string|null,
     *     version: int,
     *     definitionId: string|null,
     *     configOverrides: array<string, mixed>|null,
     * }
     */
    public function resolve(
        AbstractForm $form,
        int|string|null $tenantId = null,
        ?string $driverOverride = null,
    ): array {
        $driver = $this->driver($driverOverride);

        if ($driver instanceof DatabaseSchemaDriver) {
            $resolved = $driver->resolveWithMetadata($form, $tenantId);

            return [
                'nodes' => $resolved['nodes'],
                'driverFingerprint' => $resolved['fingerprint'],
                'driver' => $driver->name(),
                'schemaHash' => $resolved['schemaHash'],
                'version' => $resolved['version'],
                'definitionId' => $resolved['definitionId'],
                'configOverrides' => $resolved['configOverrides'],
            ];
        }

        return [
            'nodes' => $driver->resolve($form, $tenantId),
            'driverFingerprint' => $driver->fingerprint($form, $tenantId),
            'driver' => $driver->name(),
            'schemaHash' => null,
            'version' => $form->version(),
            'definitionId' => null,
            'configOverrides' => null,
        ];
    }

    /**
     * Compute the active schema driver fingerprint without hydrating node definitions.
     */
    public function fingerprint(
        AbstractForm $form,
        int|string|null $tenantId = null,
        ?string $driverOverride = null,
    ): string {
        return $this->driver($driverOverride)->fingerprint($form, $tenantId);
    }

    public function driver(?string $name = null): SchemaDriverContract
    {
        $resolvedName = ($name !== null && $name !== '') ? $name : null;

        /** @var SchemaDriverContract $driver */
        $driver = $this->schemaManager->driver($resolvedName);

        return $driver;
    }
}
