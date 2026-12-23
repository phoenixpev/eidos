<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\PaymentGatewayContract;
use Eidos\Forms\Enums\AmountMismatch;
use Eidos\Forms\Enums\PaymentStatus;
use Eidos\Forms\Events\PaymentAmountMismatched;
use Eidos\Forms\Events\PaymentConsumed;
use Eidos\Forms\Events\PaymentIntentCreated;
use Eidos\Forms\Events\PaymentOrphaned;
use Eidos\Forms\Events\PaymentRefunded;
use Eidos\Forms\Events\PaymentSucceeded;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Fields\PaymentField;
use Eidos\Forms\Payments\Models\FormPayment;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PaymentService
{
    public function __construct(
        private readonly PaymentManager $payments,
        private readonly AmountCalculator $calculator = new AmountCalculator,
        private readonly ?Dispatcher $events = null,
    ) {}

    public static function contextHash(string $contextIdempotencyKey, string $fieldPath): string
    {
        return hash('sha256', $contextIdempotencyKey.'|'.$fieldPath);
    }

    /**
     * Atomically consume a verified payment row inside the submission transaction.
     *
     * Returns true iff exactly one row transitioned from `consumed_at IS NULL`.
     */
    public function consumeAtomically(
        FormPayment $payment,
        string $submissionId,
        ?string $submissionReference = null,
    ): bool {
        $now = CarbonImmutable::now('UTC');
        $affected = DB::table($payment->getTable())
            ->where('id', $payment->id)
            ->whereNull('consumed_at')
            ->update([
                'consumed_at' => $now,
                'submission_id' => $submissionId,
                'submission_reference' => $submissionReference,
                'updated_at' => $now,
            ]);

        if ($affected !== 1) {
            return false;
        }

        $payment->consumed_at = $now;
        $payment->submission_id = $submissionId;
        $payment->submission_reference = $submissionReference;

        $this->dispatch(new PaymentConsumed(
            paymentId: $payment->id,
            formKey: $payment->form_key,
            tenantId: $payment->tenant_id,
            amount: $payment->amount,
            currency: $payment->currency,
            status: $payment->status->value,
            submissionId: $submissionId,
        ));

        return true;
    }

    /**
     * Create or update a PaymentIntent under sorted multi-key cache locks.
     *
     * Client secrets are NEVER persisted to the database.
     *
     * @param  array<string, mixed>  $validatedData
     * @return array{required: false}|array{required: true, paymentId: string, intentId: string, clientSecret: string|null, amount: int, currency: string, status: string}
     */
    public function createOrUpdateIntent(
        PaymentField $field,
        string $formKey,
        string $formClass,
        string $fieldPath,
        array $validatedData,
        string $contextIdempotencyKey,
        PaymentContext $context,
        ?string $ownedDraftId = null,
        ?string $returnTo = null,
        int $engineVersion = 1,
        int $lockSeconds = 10,
        int $blockSeconds = 3,
    ): array {
        $currency = $field->resolveCurrency($validatedData);
        $computed = $this->calculator->compute(
            validatedData: $validatedData,
            currency: $currency,
            formula: $field->getAmountFormula(),
            amountUsing: $field->getAmountCallback(),
            context: $context,
            engineVersion: $engineVersion,
        );

        if (! $computed['required']) {
            return ['required' => false];
        }

        $normalizedTenant = TenantContext::normalize($context->tenantId);
        $tenantScope = $normalizedTenant ?? '_global';
        $contextHash = self::contextHash($contextIdempotencyKey, $fieldPath);

        $lockKeys = ["fb:pay:{$tenantScope}:{$contextHash}"];
        if ($ownedDraftId !== null && $ownedDraftId !== '') {
            $lockKeys[] = "fb:pay:{$tenantScope}:draft:{$ownedDraftId}:{$fieldPath}";
        }
        sort($lockKeys);

        /** @var list<Lock> $acquired */
        $acquired = [];

        try {
            foreach ($lockKeys as $lockKey) {
                $lock = Cache::lock($lockKey, max(1, $lockSeconds));
                try {
                    if ($lock->block(max(1, $blockSeconds)) === false) {
                        throw new FormBuilderException(
                            'A payment operation is already in progress.',
                            FormErrorCode::PaymentInProgress->value,
                            423,
                        );
                    }
                } catch (LockTimeoutException $exception) {
                    throw new FormBuilderException(
                        'A payment operation is already in progress.',
                        FormErrorCode::PaymentInProgress->value,
                        423,
                        previous: $exception,
                    );
                }
                $acquired[] = $lock;
            }

            return $this->upsertUnderLock(
                field: $field,
                formKey: $formKey,
                formClass: $formClass,
                fieldPath: $fieldPath,
                normalizedTenant: $normalizedTenant,
                contextHash: $contextHash,
                ownedDraftId: $ownedDraftId,
                returnTo: $returnTo,
                amount: $computed['amount'],
                currency: $computed['currency'],
                validatedData: $validatedData,
                context: $context,
            );
        } finally {
            foreach (array_reverse($acquired) as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * Handle an amount/currency mismatch inside a DB transaction holding a row lock.
     */
    public function handleAmountMismatch(
        FormPayment $payment,
        GatewayIntent $intent,
        int $expectedAmount,
        string $expectedCurrency,
        AmountMismatch $policy,
        PaymentGatewayContract $gateway,
    ): void {
        DB::transaction(function () use ($payment, $intent, $expectedAmount, $expectedCurrency, $policy, $gateway): void {
            /** @var FormPayment|null $locked */
            $locked = FormPayment::query()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return;
            }

            $meta = is_array($locked->metadata) ? $locked->metadata : [];
            $meta['mismatch'] = [
                'expected_amount' => $expectedAmount,
                'expected_currency' => $expectedCurrency,
                'paid_amount' => $intent->amount,
                'paid_currency' => $intent->currency,
                'policy' => $policy->value,
            ];

            if ($policy === AmountMismatch::RefundAndRetry && ! ($meta['mismatch_refunded'] ?? false)) {
                $status = PaymentStatus::tryFrom($intent->status) ?? $locked->status;
                if ($status === PaymentStatus::Succeeded || $status === PaymentStatus::PartiallyRefunded) {
                    $refund = $gateway->refund($intent->id, null, "fb_refund_{$locked->id}");
                    $locked->status = PaymentStatus::Refunded;
                    $locked->amount_refunded = $refund->amount > 0 ? $refund->amount : $intent->amount;
                    $meta['mismatch_refunded'] = true;

                    $this->dispatch(new PaymentRefunded(
                        paymentId: $locked->id,
                        formKey: $locked->form_key,
                        tenantId: $locked->tenant_id,
                        amount: $locked->amount,
                        currency: $locked->currency,
                        status: $locked->status->value,
                        amountRefunded: $locked->amount_refunded,
                    ));
                } elseif ($status === PaymentStatus::RequiresCapture) {
                    $gateway->cancelIntent($intent->id, "fb_cancel_{$locked->id}");
                    $locked->status = PaymentStatus::Canceled;
                    $meta['mismatch_refunded'] = true;
                }
            }

            $locked->metadata = $meta;
            $locked->save();

            $this->dispatch(new PaymentAmountMismatched(
                paymentId: $locked->id,
                formKey: $locked->form_key,
                tenantId: $locked->tenant_id,
                expectedAmount: $expectedAmount,
                expectedCurrency: $expectedCurrency,
                paidAmount: $intent->amount,
                paidCurrency: $intent->currency,
                policy: $policy->value,
                status: $locked->status->value,
            ));
        });
    }

    /**
     * Reconcile orphaned succeeded/accepted payments and stale `creating` intents.
     *
     * @return array{orphans: int, refunded: int, synced: int}
     */
    public function reconcile(
        ?int $orphanMinutes = null,
        ?string $orphanAction = null,
        ?string $tenantId = null,
    ): array {
        $minutes = $orphanMinutes ?? $this->readPositiveInt('form-builder.payments.orphan_after_minutes', 30);
        $action = $orphanAction ?? (is_string(config('form-builder.payments.orphan_action')) ? (string) config('form-builder.payments.orphan_action') : 'event');
        $cutoff = CarbonImmutable::now('UTC')->subMinutes(max(1, $minutes));
        $staleCreatingCutoff = CarbonImmutable::now('UTC')->subMinutes(10);

        $accepted = [
            PaymentStatus::Succeeded->value,
            PaymentStatus::RequiresCapture->value,
            PaymentStatus::Processing->value,
        ];

        $query = FormPayment::query()
            ->whereIn('status', $accepted)
            ->whereNull('consumed_at')
            ->where('updated_at', '<=', $cutoff);

        if ($tenantId !== null) {
            $query->forTenant($tenantId);
        }

        $orphans = 0;
        $refunded = 0;
        foreach ($query->orderBy('id')->get() as $payment) {
            $meta = is_array($payment->metadata) ? $payment->metadata : [];
            if (($meta['orphan_reported'] ?? false) === true && $action !== 'refund') {
                continue;
            }

            $orphans++;
            $performedAction = 'event';

            if ($action === 'refund' && $payment->gateway_intent_id !== null && ! ($meta['orphan_refunded'] ?? false)) {
                $gateway = $this->payments->driver($payment->gateway);
                $refund = $gateway->refund($payment->gateway_intent_id, null, "fb_orphan_refund_{$payment->id}");
                $payment->status = PaymentStatus::Refunded;
                $payment->amount_refunded = $refund->amount > 0 ? $refund->amount : $payment->amount;
                $meta['orphan_refunded'] = true;
                $performedAction = 'refund';
                $refunded++;

                $this->dispatch(new PaymentRefunded(
                    paymentId: $payment->id,
                    formKey: $payment->form_key,
                    tenantId: $payment->tenant_id,
                    amount: $payment->amount,
                    currency: $payment->currency,
                    status: $payment->status->value,
                    amountRefunded: $payment->amount_refunded,
                ));
            }

            $meta['orphan_reported'] = true;
            $payment->metadata = $meta;
            if ($performedAction === 'event') {
                // Preserve updated_at so reporting an orphan does not reset its age for future refund runs.
                $previousTimestamps = $payment->timestamps;
                $payment->timestamps = false;
                try {
                    $payment->save();
                } finally {
                    $payment->timestamps = $previousTimestamps;
                }
            } else {
                $payment->save();
            }

            $this->dispatch(new PaymentOrphaned(
                paymentId: $payment->id,
                formKey: $payment->form_key,
                tenantId: $payment->tenant_id,
                amount: $payment->amount,
                currency: $payment->currency,
                status: $payment->status->value,
                action: $performedAction,
            ));
        }

        $creatingQuery = FormPayment::query()
            ->where('status', PaymentStatus::Creating->value)
            ->whereNotNull('gateway_intent_id')
            ->where('updated_at', '<=', $staleCreatingCutoff);

        if ($tenantId !== null) {
            $creatingQuery->forTenant($tenantId);
        }

        $synced = 0;
        foreach ($creatingQuery->orderBy('id')->get() as $payment) {
            if ($payment->gateway_intent_id === null) {
                continue;
            }

            $gateway = $this->payments->driver($payment->gateway);
            $intent = $gateway->retrieveIntent($payment->gateway_intent_id);
            $newStatus = PaymentStatus::tryFrom($intent->status);
            if ($newStatus !== null && $payment->status->canTransitionTo($newStatus)) {
                $payment->status = $newStatus;
                $payment->livemode = $intent->livemode;
                $payment->last_error_code = $intent->lastErrorCode;
                $payment->save();
                $synced++;
            }
        }

        return [
            'orphans' => $orphans,
            'refunded' => $refunded,
            'synced' => $synced,
        ];
    }

    public function fireSucceededOnce(FormPayment $payment): void
    {
        $meta = is_array($payment->metadata) ? $payment->metadata : [];
        if (($meta['succeeded_event_fired'] ?? false) === true) {
            return;
        }

        $meta['succeeded_event_fired'] = true;
        $payment->metadata = $meta;
        $payment->save();

        $this->dispatch(new PaymentSucceeded(
            paymentId: $payment->id,
            formKey: $payment->form_key,
            tenantId: $payment->tenant_id,
            amount: $payment->amount,
            currency: $payment->currency,
            status: $payment->status->value,
            gateway: $payment->gateway,
        ));
    }

    /**
     * @param  array<string, mixed>  $validatedData
     * @return array{required: true, paymentId: string, intentId: string, clientSecret: string|null, amount: int, currency: string, status: string}
     */
    private function upsertUnderLock(
        PaymentField $field,
        string $formKey,
        string $formClass,
        string $fieldPath,
        ?string $normalizedTenant,
        string $contextHash,
        ?string $ownedDraftId,
        ?string $returnTo,
        int $amount,
        string $currency,
        array $validatedData,
        PaymentContext $context,
    ): array {
        $gatewayName = $field->resolveGateway();
        $gateway = $this->payments->driver($gatewayName);
        $latest = $this->findLatestAttempt($normalizedTenant, $contextHash, $ownedDraftId, $fieldPath);

        if ($latest !== null && $latest->consumed_at !== null) {
            throw new FormBuilderException(
                'This payment has already been used.',
                FormErrorCode::PaymentAlreadyConsumed->value,
                409,
            );
        }

        $acceptedForReuse = [
            PaymentStatus::Succeeded,
            PaymentStatus::Processing,
            PaymentStatus::RequiresCapture,
        ];

        if (
            $latest !== null
            && (in_array($latest->status, $acceptedForReuse, true) || $latest->status->isUpdatable())
            && $latest->amount === $amount
            && $latest->currency === $currency
            && $latest->gateway_intent_id !== null
        ) {
            $retrieved = $gateway->retrieveIntent($latest->gateway_intent_id);

            return [
                'required' => true,
                'paymentId' => $latest->id,
                'intentId' => $latest->gateway_intent_id,
                'clientSecret' => $retrieved->clientSecret,
                'amount' => $latest->amount,
                'currency' => $latest->currency,
                'status' => $latest->status->value,
            ];
        }

        $reuseExisting = false;
        if ($latest !== null && $latest->gateway_intent_id !== null) {
            if ($latest->status->isUpdatable()) {
                $reuseExisting = true;
            } elseif ($latest->status->isPreSuccess()) {
                $gateway->cancelIntent($latest->gateway_intent_id, "fb_pi_{$latest->id}_cancel");
                $latest->status = PaymentStatus::Canceled;
                $latest->save();
            }
        }

        $payment = $reuseExisting
            ? $latest
            : FormPayment::query()->create([
                'id' => (string) Str::ulid(),
                'tenant_id' => $normalizedTenant,
                'form_key' => $formKey,
                'form_class' => $formClass,
                'field_path' => $fieldPath,
                'gateway' => $gateway->name(),
                'status' => PaymentStatus::Creating,
                'amount' => $amount,
                'currency' => $currency,
                'context_hash' => $contextHash,
                'draft_id' => $ownedDraftId,
                'return_to' => $returnTo,
                'livemode' => false,
                'metadata' => ['attempt_number' => ($latest !== null ? ((int) (($latest->metadata['attempt_number'] ?? 1))) + 1 : 1)],
            ]);

        $attempt = new PaymentAttempt(
            id: $payment->id,
            formKey: $formKey,
            fieldPath: $fieldPath,
            gateway: $payment->gateway,
            gatewayIntentId: $reuseExisting ? $payment->gateway_intent_id : null,
            status: $payment->status,
            amount: $payment->amount,
            currency: $payment->currency,
            contextHash: $contextHash,
            tenantId: $normalizedTenant,
            draftId: $ownedDraftId,
            metadata: is_array($payment->metadata) ? $payment->metadata : [],
        );

        $intentRequest = $field->buildIntentRequest($amount, $currency, $validatedData, $context);
        $intent = $gateway->upsertIntent($attempt, $intentRequest);

        $resolvedStatus = PaymentStatus::tryFrom($intent->status) ?? PaymentStatus::RequiresPaymentMethod;
        $payment->gateway_intent_id = $intent->id;
        $payment->status = $resolvedStatus;
        $payment->amount = $amount;
        $payment->currency = $currency;
        $payment->livemode = $intent->livemode;
        $payment->last_error_code = $intent->lastErrorCode;
        if ($returnTo !== null) {
            $payment->return_to = $returnTo;
        }
        $payment->save();

        if (! $reuseExisting) {
            $this->dispatch(new PaymentIntentCreated(
                paymentId: $payment->id,
                formKey: $payment->form_key,
                tenantId: $payment->tenant_id,
                amount: $payment->amount,
                currency: $payment->currency,
                status: $payment->status->value,
                gateway: $payment->gateway,
            ));
        }

        return [
            'required' => true,
            'paymentId' => $payment->id,
            'intentId' => $intent->id,
            'clientSecret' => $intent->clientSecret,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => $payment->status->value,
        ];
    }

    private function findLatestAttempt(
        ?string $normalizedTenant,
        string $contextHash,
        ?string $ownedDraftId,
        string $fieldPath,
    ): ?FormPayment {
        $query = FormPayment::query()->forTenant($normalizedTenant);

        if ($ownedDraftId !== null && $ownedDraftId !== '') {
            $query->where(static function ($nested) use ($contextHash, $ownedDraftId, $fieldPath): void {
                $nested->where('context_hash', $contextHash)
                    ->orWhere(static function ($byDraft) use ($ownedDraftId, $fieldPath): void {
                        $byDraft->where('draft_id', $ownedDraftId)
                            ->where('field_path', $fieldPath);
                    });
            });
        } else {
            $query->where('context_hash', $contextHash);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    private function dispatch(object $event): void
    {
        if ($this->events !== null) {
            $this->events->dispatch($event);

            return;
        }

        if (function_exists('event')) {
            event($event);
        }
    }

    private function readPositiveInt(string $key, int $default): int
    {
        $raw = config($key, $default);

        return is_int($raw) && $raw > 0 ? $raw : (is_numeric($raw) && (int) $raw > 0 ? (int) $raw : $default);
    }
}
