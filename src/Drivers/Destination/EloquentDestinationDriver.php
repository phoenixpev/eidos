<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Destination;

use Eidos\Forms\Contracts\DestinationDriverContract;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Persistence\EloquentPersister;
use Illuminate\Database\Eloquent\Model;
use ReflectionClass;

final class EloquentDestinationDriver implements DestinationDriverContract
{
    public function __construct(
        private readonly ?EloquentPersister $persister = null,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public function deliver(
        AbstractForm $form,
        DestinationPayload $payload,
        array $config = [],
    ): DestinationResult {
        $record = $this->resolveRecord($form, $config);
        if ($record === null) {
            return DestinationResult::failure('eloquent', 'No target Eloquent model is configured for this destination.');
        }

        /** @var array<string, mixed> $state */
        $state = isset($payload->meta['validated']) && is_array($payload->meta['validated'])
            ? $payload->meta['validated']
            : $payload->data;

        /** @var array<string, mixed> $context */
        $context = isset($payload->meta['authContext']) && is_array($payload->meta['authContext'])
            ? $payload->meta['authContext']
            : ['form' => $form, 'record' => $record];

        $persister = $this->persister ?? new EloquentPersister;
        $persisted = $persister->persist(
            record: $record,
            data: $payload->data,
            schema: $form->schema(),
            state: $state,
            context: $context,
        );

        $form->forRecord($persisted);

        $key = $persisted->getKey();
        $externalId = is_int($key) || is_string($key) ? (string) $key : null;

        return DestinationResult::success(
            driver: 'eloquent',
            externalId: $externalId,
            meta: ['model' => $persisted::class],
        );
    }

    public function isTransactional(): bool
    {
        return true;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function resolveRecord(AbstractForm $form, array $config): ?Model
    {
        $bound = $form->getRecord();
        if ($bound !== null) {
            return $bound;
        }

        $modelClass = $config['model'] ?? null;
        if (! is_string($modelClass) || $modelClass === '' || ! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            return null;
        }

        if (! (new ReflectionClass($modelClass))->isInstantiable()) {
            return null;
        }

        return new $modelClass;
    }
}
