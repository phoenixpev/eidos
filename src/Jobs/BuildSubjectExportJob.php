<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Closure;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Privacy\Dsr\DsrService;
use Eidos\Forms\Privacy\Models\FormDsrRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Queue\InteractsWithQueue;
use InvalidArgumentException;

final class BuildSubjectExportJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $requestId,
        public readonly ?string $tenantId = null,
        public readonly bool $includePdf = false,
        public readonly ?string $actorType = null,
        public readonly ?string $actorId = null,
        public int $timeout = 1200,
        public readonly ?string $passwordNotificationClass = null,
    ) {}

    public function handle(): void
    {
        $container = IlluminateContainer::getInstance();
        $registry = $container->bound(FormBuilderRegistry::class)
            ? $container->make(FormBuilderRegistry::class)
            : null;
        $previousResolver = $registry?->getTenantResolverCallback();
        $teardown = null;
        $dsr = null;

        try {
            if ($registry !== null) {
                $tenantId = $this->tenantId;
                $registry->resolveTenantUsing(static fn (): ?string => $tenantId);
                $initializer = $registry->getJobTenantInitializer();
                if ($initializer !== null) {
                    $maybeTeardown = $initializer($tenantId);
                    if ($maybeTeardown instanceof Closure) {
                        $teardown = $maybeTeardown;
                    }
                }
            }

            /** @var FormDsrRequest|null $request */
            $request = FormDsrRequest::query()
                ->whereKey($this->requestId)
                ->forTenant($this->tenantId)
                ->first();

            if ($request === null) {
                return;
            }

            $actor = $this->resolveActor($this->actorType, $this->actorId);
            $encryptZip = $this->resolveZipEncryptionEnabled($container);
            $notificationClass = $this->resolveNotificationClass($container);

            if ($encryptZip) {
                $this->assertPasswordDeliveryTarget($actor, $notificationClass);
            }

            $dsr = $container->make(DsrService::class);
            $exported = $dsr->export(
                request: $request,
                by: $actor,
                includePdf: $this->includePdf,
            );
            $password = $dsr->consumeLastExportPassword();

            if ($password !== null) {
                $this->assertPasswordDeliveryTarget($actor, $notificationClass);
                /** @var class-string<BaseNotification> $notificationClass */
                /** @var Authenticatable $actor */
                $notification = $container->make($notificationClass, [
                    'request' => $exported,
                    'password' => $password,
                    'exportPath' => $exported->export_path,
                    'expiresAt' => $exported->export_expires_at,
                ]);

                if (! $notification instanceof BaseNotification) {
                    throw new InvalidArgumentException("Configured DSR export password notification [{$notificationClass}] must extend ".BaseNotification::class.'.');
                }

                $container->make(NotificationDispatcher::class)->send($actor, $notification);
            }
        } finally {
            $dsr?->consumeLastExportPassword();

            if ($teardown instanceof Closure) {
                $teardown();
            }

            $registry?->resolveTenantUsing($previousResolver);
        }
    }

    private function resolveZipEncryptionEnabled(Container $container): bool
    {
        if (! $container->bound('config')) {
            return true;
        }

        $value = $container->make('config')->get('form-builder.privacy.dsr.zip_encryption', true);
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                'aes256' => true,
                'none' => false,
                default => throw new InvalidArgumentException(
                    "Invalid form-builder.privacy.dsr.zip_encryption value [{$value}]; expected true, false, 'aes256', or 'none'.",
                ),
            };
        }

        throw new InvalidArgumentException(
            'Invalid form-builder.privacy.dsr.zip_encryption value of type ['.get_debug_type($value)."]; expected true, false, 'aes256', or 'none'.",
        );
    }

    /**
     * @return class-string<BaseNotification>|null
     */
    private function resolveNotificationClass(Container $container): ?string
    {
        $configured = $this->passwordNotificationClass;
        if ($configured === null && $container->bound('config')) {
            $raw = $container->make('config')->get('form-builder.privacy.dsr.export_password_notification');
            $configured = is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
        }

        if ($configured === null) {
            return null;
        }

        if (! class_exists($configured) || ! is_a($configured, BaseNotification::class, true)) {
            throw new InvalidArgumentException("Configured DSR export password notification [{$configured}] must extend ".BaseNotification::class.'.');
        }

        return $configured;
    }

    /**
     * @param  class-string<BaseNotification>|null  $notificationClass
     */
    private function assertPasswordDeliveryTarget(?Authenticatable $actor, ?string $notificationClass): void
    {
        if ($notificationClass === null || $actor === null || ! method_exists($actor, 'notify')) {
            throw new InvalidArgumentException(
                'Queued encrypted DSR exports require a notifiable actor and a configured export password notification class (form-builder.privacy.dsr.export_password_notification).',
            );
        }
    }

    private function resolveActor(?string $actorType, ?string $actorId): ?Authenticatable
    {
        if (
            $actorType === null
            || $actorId === null
            || ! class_exists($actorType)
            || ! is_subclass_of($actorType, Model::class)
        ) {
            return null;
        }

        /** @var class-string<Model> $modelClass */
        $modelClass = $actorType;
        $found = $modelClass::query()->find($actorId);

        return $found instanceof Authenticatable ? $found : null;
    }
}
