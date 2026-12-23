<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Carbon\CarbonImmutable;
use Eidos\Forms\Enums\PaymentStatus;
use Eidos\Forms\Events\PaymentDisputed;
use Eidos\Forms\Events\PaymentFailed;
use Eidos\Forms\Events\PaymentRefunded;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Payments\Models\FormPayment;
use Eidos\Forms\Payments\Models\FormPaymentEvent;
use Eidos\Forms\Payments\PaymentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ProcessPaymentWebhookJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public int $timeout = 60;

    public function __construct(
        public readonly string $eventRowId,
    ) {}

    public function handle(PaymentService $paymentService): void
    {
        DB::transaction(function () use ($paymentService): void {
            /** @var FormPaymentEvent|null $eventRow */
            $eventRow = FormPaymentEvent::query()
                ->whereKey($this->eventRowId)
                ->lockForUpdate()
                ->first();

            if ($eventRow === null || $eventRow->processed_at !== null) {
                return;
            }

            $payload = is_array($eventRow->payload) ? $eventRow->payload : [];
            $object = isset($payload['data']) && is_array($payload['data']) && isset($payload['data']['object']) && is_array($payload['data']['object'])
                ? $payload['data']['object']
                : [];
            $metadata = isset($object['metadata']) && is_array($object['metadata']) ? $object['metadata'] : [];

            $paymentId = isset($metadata['fb_payment_id']) && is_string($metadata['fb_payment_id']) && $metadata['fb_payment_id'] !== ''
                ? $metadata['fb_payment_id']
                : null;
            $intentId = $this->extractIntentId($eventRow->type, $object);

            $paymentQuery = FormPayment::query();
            if ($paymentId !== null) {
                $paymentQuery->whereKey($paymentId);
            } elseif ($intentId !== null) {
                $paymentQuery->where('gateway', $eventRow->gateway)
                    ->where('gateway_intent_id', $intentId);
            } else {
                $eventRow->error = 'missing_payment_reference';
                $eventRow->processed_at = CarbonImmutable::now('UTC');
                $eventRow->save();

                Log::warning('Payment webhook event skipped.', [
                    'event_row_id' => $eventRow->id,
                    'gateway' => $eventRow->gateway,
                    'event_id' => $eventRow->event_id,
                    'event_type' => $eventRow->type,
                    'reason' => 'missing_payment_reference',
                ]);

                return;
            }

            /** @var FormPayment|null $payment */
            $payment = $paymentQuery->lockForUpdate()->first();
            if ($payment === null) {
                $eventRow->error = 'unmatched_payment';
                $eventRow->processed_at = CarbonImmutable::now('UTC');
                $eventRow->save();

                Log::warning('Payment webhook event skipped.', [
                    'event_row_id' => $eventRow->id,
                    'gateway' => $eventRow->gateway,
                    'event_id' => $eventRow->event_id,
                    'event_type' => $eventRow->type,
                    'reason' => 'unmatched_payment',
                ]);

                return;
            }

            $eventRow->payment_id = $payment->id;
            $eventRow->tenant_id = $payment->tenant_id;

            $eventCreated = isset($payload['created']) && is_numeric($payload['created'])
                ? CarbonImmutable::createFromTimestampUTC((int) $payload['created'])
                : CarbonImmutable::now('UTC');

            $isOlder = $payment->last_event_at !== null && $eventCreated->lessThan($payment->last_event_at);

            $targetStatus = $this->resolveTargetStatus($eventRow->type, $payment, $object);
            if ($isOlder) {
                $eventRow->error = 'ignored_out_of_order';

                Log::warning('Payment webhook event skipped.', [
                    'event_row_id' => $eventRow->id,
                    'payment_id' => $payment->id,
                    'gateway' => $eventRow->gateway,
                    'event_id' => $eventRow->event_id,
                    'event_type' => $eventRow->type,
                    'reason' => 'ignored_out_of_order',
                ]);
            } elseif ($targetStatus === null || ! $payment->status->canTransitionTo($targetStatus)) {
                $eventRow->error = 'ignored_invalid_transition';

                Log::warning('Payment webhook event skipped.', [
                    'event_row_id' => $eventRow->id,
                    'payment_id' => $payment->id,
                    'gateway' => $eventRow->gateway,
                    'event_id' => $eventRow->event_id,
                    'event_type' => $eventRow->type,
                    'current_status' => $payment->status->value,
                    'target_status' => $targetStatus?->value,
                    'reason' => 'ignored_invalid_transition',
                ]);
            } else {
                $payment->status = $targetStatus;
                $payment->last_event_id = $eventRow->event_id;
                $payment->last_event_at = $eventCreated;

                if ($intentId !== null && $payment->gateway_intent_id === null) {
                    $payment->gateway_intent_id = $intentId;
                }

                if ($eventRow->type === 'payment_intent.payment_failed') {
                    $errorCode = null;
                    if (isset($object['last_payment_error']) && is_array($object['last_payment_error']) && isset($object['last_payment_error']['code']) && is_string($object['last_payment_error']['code'])) {
                        $errorCode = substr($object['last_payment_error']['code'], 0, 64);
                    }
                    $payment->last_error_code = $errorCode;
                }

                if ($eventRow->type === 'charge.refunded' && isset($object['amount_refunded']) && is_numeric($object['amount_refunded'])) {
                    $payment->amount_refunded = max($payment->amount_refunded, (int) $object['amount_refunded']);
                }

                $payment->save();
                $eventRow->error = null;

                $this->emitEventForTransition($eventRow->type, $payment, $paymentService);
            }

            $eventRow->processed_at = CarbonImmutable::now('UTC');
            $eventRow->save();
        });
    }

    public function failed(Throwable $exception): void
    {
        $safeCode = $exception instanceof FormBuilderException
            ? $exception->errorCode
            : $exception::class;
        $safeCode = substr($safeCode, 0, 255);

        Log::error('Payment webhook job failed permanently.', [
            'event_row_id' => $this->eventRowId,
            'exception_class' => $exception::class,
            'error_code' => $safeCode,
        ]);

        try {
            FormPaymentEvent::query()
                ->whereKey($this->eventRowId)
                ->update(['error' => $safeCode]);
        } catch (Throwable $hookException) {
            Log::error('Payment webhook job failed() handler could not update event row.', [
                'event_row_id' => $this->eventRowId,
                'exception_class' => $hookException::class,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function extractIntentId(string $type, array $object): ?string
    {
        if (str_starts_with($type, 'payment_intent.')) {
            return isset($object['id']) && is_string($object['id']) && $object['id'] !== '' ? $object['id'] : null;
        }

        if (isset($object['payment_intent']) && is_string($object['payment_intent']) && $object['payment_intent'] !== '') {
            return $object['payment_intent'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function resolveTargetStatus(string $type, FormPayment $payment, array $object): ?PaymentStatus
    {
        return match ($type) {
            'payment_intent.succeeded' => PaymentStatus::Succeeded,
            'payment_intent.processing' => PaymentStatus::Processing,
            'payment_intent.payment_failed' => PaymentStatus::Failed,
            'payment_intent.canceled' => PaymentStatus::Canceled,
            'payment_intent.requires_action' => PaymentStatus::RequiresAction,
            'payment_intent.amount_capturable_updated' => PaymentStatus::RequiresCapture,
            'charge.refunded' => $this->resolveRefundStatus($payment, $object),
            'charge.dispute.created' => PaymentStatus::Disputed,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function resolveRefundStatus(FormPayment $payment, array $object): PaymentStatus
    {
        $refunded = isset($object['amount_refunded']) && is_numeric($object['amount_refunded'])
            ? (int) $object['amount_refunded']
            : $payment->amount;

        return $refunded >= $payment->amount
            ? PaymentStatus::Refunded
            : PaymentStatus::PartiallyRefunded;
    }

    private function emitEventForTransition(string $type, FormPayment $payment, PaymentService $paymentService): void
    {
        match ($type) {
            'payment_intent.succeeded' => $paymentService->fireSucceededOnce($payment),
            'payment_intent.payment_failed' => event(new PaymentFailed(
                paymentId: $payment->id,
                formKey: $payment->form_key,
                tenantId: $payment->tenant_id,
                amount: $payment->amount,
                currency: $payment->currency,
                status: $payment->status->value,
                errorCode: $payment->last_error_code,
            )),
            'charge.refunded' => event(new PaymentRefunded(
                paymentId: $payment->id,
                formKey: $payment->form_key,
                tenantId: $payment->tenant_id,
                amount: $payment->amount,
                currency: $payment->currency,
                status: $payment->status->value,
                amountRefunded: $payment->amount_refunded,
            )),
            'charge.dispute.created' => event(new PaymentDisputed(
                paymentId: $payment->id,
                formKey: $payment->form_key,
                tenantId: $payment->tenant_id,
                amount: $payment->amount,
                currency: $payment->currency,
                status: $payment->status->value,
            )),
            default => null,
        };
    }
}
