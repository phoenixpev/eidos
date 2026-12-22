<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\PaymentGatewayContract;
use Eidos\Forms\Enums\PaymentStatus;
use Eidos\Forms\Exceptions\InvalidWebhookSignatureException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

final class FakePaymentGateway implements PaymentGatewayContract
{
    /** @var array<string, GatewayIntent> */
    public array $intents = [];

    /** @var list<array{idempotencyKey: string, operation: string, intentId: string, amount: int, currency: string}> */
    public array $operations = [];

    /** @var list<array{idempotencyKey: string, intentId: string, amount: int|null}> */
    public array $refunds = [];

    /** @var list<string> */
    public array $cancellations = [];

    public bool $livemode = false;

    public string $webhookSecret = 'whsec_fake_test_secret';

    public PaymentStatus $defaultStatus = PaymentStatus::RequiresPaymentMethod;

    public function name(): string
    {
        return 'fake';
    }

    public function isLiveMode(): bool
    {
        return $this->livemode;
    }

    public function seedIntent(GatewayIntent $intent): self
    {
        $this->intents[$intent->id] = $intent;

        return $this;
    }

    public function upsertIntent(PaymentAttempt $attempt, IntentRequest $request): GatewayIntent
    {
        $isUpdate = $attempt->gatewayIntentId !== null
            && $attempt->gatewayIntentId !== ''
            && isset($this->intents[$attempt->gatewayIntentId])
            && $attempt->status->isUpdatable();

        if ($isUpdate) {
            $intentId = (string) $attempt->gatewayIntentId;
            $intent = $this->intents[$intentId];
            $intent->amount = $request->amount;
            $intent->currency = strtolower($request->currency);

            $this->operations[] = [
                'idempotencyKey' => "fb_pi_{$attempt->id}_u_{$request->amount}_{$request->currency}",
                'operation' => 'update',
                'intentId' => $intentId,
                'amount' => $request->amount,
                'currency' => strtolower($request->currency),
            ];

            return $intent;
        }

        $intentId = 'pi_fake_'.strtolower(Str::random(16));
        $metadata = array_merge($request->metadata, [
            'fb_payment_id' => $attempt->id,
            'fb_form_key' => $attempt->formKey,
            'fb_tenant_id' => $attempt->tenantId !== null ? (string) $attempt->tenantId : '',
            'fb_context_hash' => $attempt->contextHash,
        ]);

        $intent = new GatewayIntent(
            id: $intentId,
            status: $this->defaultStatus->value,
            amount: $request->amount,
            currency: strtolower($request->currency),
            metadata: $metadata,
            clientSecret: "{$intentId}_secret_".Str::random(16),
            livemode: $this->livemode,
        );

        $this->intents[$intentId] = $intent;
        $this->operations[] = [
            'idempotencyKey' => "fb_pi_{$attempt->id}",
            'operation' => 'create',
            'intentId' => $intentId,
            'amount' => $request->amount,
            'currency' => strtolower($request->currency),
        ];

        return $intent;
    }

    public function retrieveIntent(string $intentId): GatewayIntent
    {
        if (! isset($this->intents[$intentId])) {
            throw new \RuntimeException("Fake intent [{$intentId}] not found.");
        }

        return $this->intents[$intentId];
    }

    public function cancelIntent(string $intentId, string $idempotencyKey): GatewayIntent
    {
        $intent = $this->retrieveIntent($intentId);
        $intent->status = PaymentStatus::Canceled->value;
        $this->cancellations[] = $idempotencyKey;

        return $intent;
    }

    public function refund(string $intentId, ?int $amountMinor, string $idempotencyKey): GatewayRefund
    {
        $intent = $this->retrieveIntent($intentId);
        $refundAmount = $amountMinor ?? $intent->amount;
        $intent->status = $refundAmount < $intent->amount
            ? PaymentStatus::PartiallyRefunded->value
            : PaymentStatus::Refunded->value;

        $this->refunds[] = [
            'idempotencyKey' => $idempotencyKey,
            'intentId' => $intentId,
            'amount' => $amountMinor,
        ];

        return new GatewayRefund(
            id: 're_fake_'.strtolower(Str::random(12)),
            intentId: $intentId,
            amount: $refundAmount,
            currency: $intent->currency,
            status: 'succeeded',
        );
    }

    public function parseWebhook(Request $request): GatewayEvent
    {
        if ($this->webhookSecret === '') {
            throw InvalidWebhookSignatureException::misconfigured('Fake webhook secret not configured.');
        }

        $header = $request->header('Stripe-Signature');
        if (! is_string($header) || $header === '') {
            throw InvalidWebhookSignatureException::invalidSignature('Missing signature.');
        }

        $verifier = new StripeGateway(webhookSecrets: [$this->webhookSecret]);

        return $verifier->parseWebhook($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function clientConfig(PaymentContext $context): array
    {
        return [
            'publishableKey' => 'pk_test_fake',
            'locale' => $context->locale,
        ];
    }

    public function assertNoIntentCreated(): void
    {
        $creates = array_filter($this->operations, static fn (array $op): bool => $op['operation'] === 'create');
        Assert::assertCount(0, $creates, 'Expected no payment intents to be created.');
    }

    public function assertIntentCreatedCount(int $expected): void
    {
        $creates = array_filter($this->operations, static fn (array $op): bool => $op['operation'] === 'create');
        Assert::assertCount($expected, $creates, "Expected exactly {$expected} payment intent(s) to be created.");
    }

    public function assertRefunded(string $idempotencyKey): void
    {
        $matches = array_filter($this->refunds, static fn (array $r): bool => $r['idempotencyKey'] === $idempotencyKey);
        Assert::assertNotEmpty($matches, "Expected refund with idempotency key [{$idempotencyKey}].");
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function buildEvent(string $eventId, string $type, string $intentId, ?CarbonImmutable $createdAt = null, array $data = []): GatewayEvent
    {
        return new GatewayEvent(
            gateway: $this->name(),
            eventId: $eventId,
            type: $type,
            intentId: $intentId,
            amountRefunded: isset($data['amount_refunded']) && is_numeric($data['amount_refunded']) ? (int) $data['amount_refunded'] : null,
            errorCode: isset($data['error_code']) && is_string($data['error_code']) ? $data['error_code'] : null,
            createdAt: $createdAt ?? CarbonImmutable::now('UTC'),
            payload: $data,
            metadata: isset($data['metadata']) && is_array($data['metadata']) ? $data['metadata'] : [],
        );
    }
}
