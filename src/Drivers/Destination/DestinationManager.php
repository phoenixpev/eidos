<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Destination;

use Eidos\Forms\Contracts\DestinationDriverContract;
use Eidos\Forms\Persistence\EloquentPersister;
use Eidos\Forms\Support\WebhookUrlGuard;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Manager;

final class DestinationManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.destinations.default', 'eloquent');

        return is_string($driver) && $driver !== '' ? $driver : 'eloquent';
    }

    public function createEloquentDriver(): DestinationDriverContract
    {
        $persister = $this->container->make(EloquentPersister::class);

        return new EloquentDestinationDriver($persister);
    }

    public function createWebhookDriver(): DestinationDriverContract
    {
        $urlGuard = $this->container->make(WebhookUrlGuard::class);
        $http = $this->container->make(HttpFactory::class);
        $defaults = $this->config->get('form-builder.destinations.webhook', []);

        /** @var array<string, mixed> $webhookDefaults */
        $webhookDefaults = is_array($defaults) ? $defaults : [];

        return new WebhookDestinationDriver(
            urlGuard: $urlGuard,
            http: $http,
            defaults: $webhookDefaults,
        );
    }

    public function createMailDriver(): DestinationDriverContract
    {
        $mailer = $this->container->bound('mail.manager')
            ? $this->container->make('mail.manager')
            : $this->container->make(MailFactory::class);
        $defaults = $this->config->get('form-builder.destinations.mail', []);

        /** @var array<string, mixed> $mailDefaults */
        $mailDefaults = is_array($defaults) ? $defaults : [];

        return new MailDestinationDriver(
            mailer: $mailer instanceof MailFactory ? $mailer : null,
            defaults: $mailDefaults,
        );
    }
}
