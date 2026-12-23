<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

use Eidos\Forms\Contracts\PaymentGatewayContract;
use Illuminate\Support\Manager;

final class PaymentManager extends Manager
{
    private ?FakePaymentGateway $fakeInstance = null;

    private bool $faking = false;

    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.payments.default', 'stripe');

        return is_string($driver) && trim($driver) !== '' ? trim($driver) : 'stripe';
    }

    /**
     * @param  string|null  $driver
     */
    public function driver($driver = null): PaymentGatewayContract
    {
        if ($this->faking && $this->fakeInstance !== null) {
            return $this->fakeInstance;
        }

        /** @var PaymentGatewayContract $resolved */
        $resolved = parent::driver($driver);

        return $resolved;
    }

    public function fake(?FakePaymentGateway $gateway = null): FakePaymentGateway
    {
        $fake = $gateway ?? new FakePaymentGateway;
        $this->fakeInstance = $fake;
        $this->faking = true;
        $this->drivers['fake'] = $fake;

        return $fake;
    }

    public function isFaking(): bool
    {
        return $this->faking;
    }

    public function clearFake(): void
    {
        $this->faking = false;
        $this->fakeInstance = null;
        $this->forgetDrivers();
    }

    public function assertNoIntentCreated(): void
    {
        ($this->fakeInstance ?? new FakePaymentGateway)->assertNoIntentCreated();
    }

    public function createStripeDriver(): PaymentGatewayContract
    {
        $raw = $this->config->get('form-builder.payments.drivers.stripe', []);
        /** @var array<string, mixed> $cfg */
        $cfg = is_array($raw) ? $raw : [];

        $rawSecrets = $cfg['webhook_secrets'] ?? [];
        $secrets = [];
        if (is_string($rawSecrets)) {
            $rawSecrets = explode(',', $rawSecrets);
        }
        if (is_array($rawSecrets)) {
            foreach ($rawSecrets as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $secrets[] = trim($item);
                }
            }
        }

        $version = isset($cfg['stripe_version']) && is_string($cfg['stripe_version']) && trim($cfg['stripe_version']) !== ''
            ? trim($cfg['stripe_version'])
            : null;

        return new StripeGateway(
            secret: isset($cfg['secret']) && is_string($cfg['secret']) ? trim($cfg['secret']) : '',
            publishableKey: isset($cfg['publishable_key']) && is_string($cfg['publishable_key']) ? trim($cfg['publishable_key']) : '',
            webhookSecrets: $secrets,
            stripeVersion: $version,
            webhookTolerance: $this->positiveInt($cfg['webhook_tolerance'] ?? null, 300),
            timeoutSeconds: $this->positiveInt($cfg['timeout_seconds'] ?? null, 10),
            maxNetworkRetries: $this->nonNegativeInt($cfg['max_network_retries'] ?? null, 2),
        );
    }

    public function createFakeDriver(): PaymentGatewayContract
    {
        return $this->fakeInstance ?? new FakePaymentGateway;
    }

    private function positiveInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }

    private function nonNegativeInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value >= 0) {
            return (int) $value;
        }

        return $default;
    }
}
