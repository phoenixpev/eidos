<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Forms\AbstractForm;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Request-scoped container holding per-request form builder state safely under Octane/Swoole/FrankenPHP.
 */
final class FormBuilderContext
{
    public const TRANSPORT_INERTIA = 'inertia';

    public const TRANSPORT_HEADLESS = 'headless';

    public const TRANSPORT_EMBED = 'embed';

    private ?AbstractForm $form = null;

    private ?Authenticatable $user = null;

    private int|string|null $tenantId = null;

    private string $locale;

    private string $timezone;

    private string $transport = self::TRANSPORT_INERTIA;

    /** @var array<string, mixed> */
    private array $attributes = [];

    public function __construct(
        private readonly string $defaultLocale = 'en',
        private readonly string $defaultTimezone = 'UTC',
    ) {
        $this->locale = $defaultLocale;
        $this->timezone = $defaultTimezone;
    }

    public function form(): ?AbstractForm
    {
        return $this->form;
    }

    public function setForm(?AbstractForm $form): void
    {
        $this->form = $form;
    }

    public function user(): ?Authenticatable
    {
        return $this->user;
    }

    public function setUser(?Authenticatable $user): void
    {
        $this->user = $user;
    }

    public function tenantId(): int|string|null
    {
        return $this->tenantId;
    }

    public function setTenantId(int|string|null $tenantId): void
    {
        $this->tenantId = $tenantId;
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
    }

    public function timezone(): string
    {
        return $this->timezone;
    }

    public function setTimezone(string $timezone): void
    {
        $this->timezone = $timezone;
    }

    public function transport(): string
    {
        return $this->transport;
    }

    public function setTransport(string $transport): void
    {
        $this->transport = $transport;
    }

    public function set(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->attributes) ? $this->attributes[$key] : $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->attributes);
    }

    public function forget(string $key): void
    {
        unset($this->attributes[$key]);
    }

    public function flush(): void
    {
        $this->form = null;
        $this->user = null;
        $this->tenantId = null;
        $this->locale = $this->defaultLocale;
        $this->timezone = $this->defaultTimezone;
        $this->transport = self::TRANSPORT_INERTIA;
        $this->attributes = [];
    }
}
