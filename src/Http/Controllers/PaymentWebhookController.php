<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\InvalidWebhookSignatureException;
use Eidos\Forms\Jobs\ProcessPaymentWebhookJob;
use Eidos\Forms\Payments\Models\FormPaymentEvent;
use Eidos\Forms\Payments\PaymentManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * CSRF-exempt payment webhook endpoint authenticated solely by gateway signature.
 */
final class PaymentWebhookController
{
    public function __construct(
        private readonly PaymentManager $manager,
    ) {}

    public function __invoke(Request $request, string $gateway): JsonResponse
    {
        try {
            $driver = $this->manager->driver($gateway);
        } catch (InvalidArgumentException) {
            return new JsonResponse([
                'error' => 'unknown_gateway',
                'code' => 'unknown_gateway',
                'message' => 'Unknown payment gateway.',
            ], 404);
        }

        try {
            $event = $driver->parseWebhook($request);
        } catch (InvalidWebhookSignatureException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode);
        }

        $table = FormPaymentEvent::configuredTable();
        $now = CarbonImmutable::now('UTC');
        $encryptedPayload = Crypt::encryptString(json_encode($event->payload, JSON_THROW_ON_ERROR));

        DB::table($table)->insertOrIgnore([
            'id' => (string) Str::ulid(),
            'tenant_id' => null,
            'gateway' => $event->gateway,
            'event_id' => $event->eventId,
            'type' => substr($event->type, 0, 128),
            'payment_id' => null,
            'payload' => $encryptedPayload,
            'processed_at' => null,
            'error' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /** @var FormPaymentEvent|null $row */
        $row = FormPaymentEvent::query()
            ->where('gateway', $event->gateway)
            ->where('event_id', $event->eventId)
            ->first();

        if ($row === null || $row->processed_at !== null) {
            return new JsonResponse(['received' => true], 200);
        }

        $job = new ProcessPaymentWebhookJob($row->id);
        $queue = config('form-builder.payments.queue');
        if (is_string($queue) && trim($queue) !== '') {
            $job->onQueue(trim($queue));
        }

        dispatch($job);

        return new JsonResponse(['received' => true], 200);
    }
}
