<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Exceptions\InvalidWebhookSignatureException;
use Eidos\Forms\Payments\GatewayEvent;
use Eidos\Forms\Payments\GatewayIntent;
use Eidos\Forms\Payments\GatewayRefund;
use Eidos\Forms\Payments\IntentRequest;
use Eidos\Forms\Payments\PaymentAttempt;
use Eidos\Forms\Payments\PaymentContext;
use Illuminate\Http\Request;

interface PaymentGatewayContract
{
    public function name(): string;

    /**
     * Create or update the gateway intent for this attempt.
     *
     * Must be idempotent per (attempt id, amount, currency).
     */
    public function upsertIntent(PaymentAttempt $attempt, IntentRequest $request): GatewayIntent;

    public function retrieveIntent(string $intentId): GatewayIntent;

    public function cancelIntent(string $intentId, string $idempotencyKey): GatewayIntent;

    public function refund(string $intentId, ?int $amountMinor, string $idempotencyKey): GatewayRefund;

    /**
     * Verify webhook signature and parse event payload.
     *
     * @throws InvalidWebhookSignatureException
     */
    public function parseWebhook(Request $request): GatewayEvent;

    /**
     * Client descriptor serialized into the field schema (publishable key, locale, etc.).
     *
     * @return array<string, mixed>
     */
    public function clientConfig(PaymentContext $context): array;
}
