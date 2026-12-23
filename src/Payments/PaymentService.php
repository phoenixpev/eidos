<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\PaymentGatewayContract;
use Eidos\Forms\Enums\AmountMismatch;
use Eidos\Forms\Enums\PaymentStatus;
use Eidos\Forms\Events\PaymentAmountMismatched;
use Eidos\Forms\Events\PaymentConsumed;
use Eidos\Forms\Events\PaymentFailed;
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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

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

        /** @var FormPayment|null $consumed */
        $consumed = DB::transaction(static function () use ($payment, $submissionId, $submissionReference, $now): ?FormPayment {
            /** @var FormPayment|null $locked */
            $locked = FormPayment::query()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->first();

            $allowedStatuses = [
                PaymentStatus::Succeeded,
                PaymentStatus::RequiresCapture,
                PaymentStatus::Processing,
            ];
            $meta = is_array($locked?->metadata) ? $locked->metadata : [];

            if (
                $locked === null
                || $locked->consumed_at !== null
                || ! in_array($locked->status, $allowedStatuses, true)
                || ($meta['orphan_refund_in_progress'] ?? false) === true
                || ($meta['orphan_refunded'] ?? false) === true
                || ($meta['mismatch_refund_in_progress'] ?? false) === true
                || ($meta['mismatch_refunded'] ?? false) === true
            ) {
                return null;
            }

            $affected = DB::table($locked->getTable())
                ->where('id', $locked->id)
                ->whereNull('consumed_at')
                ->update([
                    'consumed_at' => $now,
                    'submission_id' => $submissionId,
                    'submission_reference' => $submissionReference,
                    'updated_at' => $now,
                ]);

            return $affected === 1 ? $locked : null;
        });

        if ($consumed === null) {
            return false;
        }

        $payment->consumed_at = $now;
        $payment->submission_id = $submissionId;
        $payment->submission_reference = $submissionReference;
        $payment->status = $consumed->status;

        $event = new PaymentConsumed(
            paymentId: $consumed->id,
            formKey: $consumed->form_key,
            tenantId: $consumed->tenant_id,
            amount: $consumed->amount,
            currency: $consumed->currency,
            status: $consumed->status->value,
            submissionId: $submissionId,
        );

        DB::afterCommit(function () use ($event): void {
            $this->dispatch($event);
        });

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
     * Handle an amount/currency mismatch without holding a row lock across gateway HTTP calls.
     */
    public function handleAmountMismatch(
        FormPayment $payment,
        GatewayIntent $intent,
        int $expectedAmount,
        string $expectedCurrency,
        AmountMismatch $policy,
        PaymentGatewayContract $gateway,
    ): void {
        /** @var array{action: 'none'|'refund'|'cancel', payment_id: string}|null $claim */
        $claim = DB::transaction(function () use ($payment, $intent, $expectedAmount, $expectedCurrency, $policy): ?array {
            /** @var FormPayment|null $locked */
            $locked = FormPayment::query()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return null;
            }

            $meta = is_array($locked->metadata) ? $locked->metadata : [];
            $meta['mismatch'] = [
                'expected_amount' => $expectedAmount,
                'expected_currency' => $expectedCurrency,
                'paid_amount' => $intent->amount,
                'paid_currency' => $intent->currency,
                'policy' => $policy->value,
            ];

            $action = 'none';
            $alreadyRefunded = ($meta['mismatch_refunded'] ?? false) === true;
            $inProgress = ($meta['mismatch_refund_in_progress'] ?? false) === true;
            $orphanRefunded = ($meta['orphan_refunded'] ?? false) === true;
            $orphanInProgress = ($meta['orphan_refund_in_progress'] ?? false) === true;
            $refundableStatuses = [
                PaymentStatus::Succeeded,
                PaymentStatus::RequiresCapture,
                PaymentStatus::PartiallyRefunded,
            ];

            if (
                $policy === AmountMismatch::RefundAndRetry
                && $locked->consumed_at === null
                && ! $alreadyRefunded
                && ! $inProgress
                && ! $orphanRefunded
                && ! $orphanInProgress
                && in_array($locked->status, $refundableStatuses, true)
            ) {
                $status = PaymentStatus::tryFrom($intent->status) ?? $locked->status;
                if ($status === PaymentStatus::Succeeded || $status === PaymentStatus::PartiallyRefunded) {
                    $action = 'refund';
                    $meta['mismatch_refund_in_progress'] = true;
                } elseif ($status === PaymentStatus::RequiresCapture) {
                    $action = 'cancel';
                    $meta['mismatch_refund_in_progress'] = true;
                }
            }

            $locked->metadata = $meta;
            $locked->save();

            if ($action === 'none') {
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
            }

            return [
                'action' => $action,
                'payment_id' => $locked->id,
            ];
        });

        if ($claim === null || $claim['action'] === 'none') {
            return;
        }

        $refundAmount = null;
        try {
            if ($claim['action'] === 'refund') {
                $refund = $gateway->refund($intent->id, null, "fb_refund_{$claim['payment_id']}");
                $refundAmount = $refund->amount > 0 ? $refund->amount : $intent->amount;
            } else {
                $gateway->cancelIntent($intent->id, "fb_cancel_{$claim['payment_id']}");
            }
        } catch (Throwable $exception) {
            try {
                DB::transaction(static function () use ($claim): void {
                    /** @var FormPayment|null $locked */
                    $locked = FormPayment::query()
                        ->whereKey($claim['payment_id'])
                        ->lockForUpdate()
                        ->first();

                    if ($locked === null) {
                        return;
                    }

                    $meta = is_array($locked->metadata) ? $locked->metadata : [];
                    unset($meta['mismatch_refund_in_progress']);
                    $locked->metadata = $meta;
                    $locked->save();
                });
            } catch (Throwable) {
                // Preserve the original gateway failure.
            }

            throw $exception;
        }

        DB::transaction(function () use ($claim, $refundAmount, $expectedAmount, $expectedCurrency, $intent, $policy): void {
            /** @var FormPayment|null $locked */
            $locked = FormPayment::query()
                ->whereKey($claim['payment_id'])
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return;
            }

            $meta = is_array($locked->metadata) ? $locked->metadata : [];
            unset($meta['mismatch_refund_in_progress']);
            $meta['mismatch_refunded'] = true;
            $locked->metadata = $meta;

            if ($claim['action'] === 'refund') {
                $locked->status = PaymentStatus::Refunded;
                $locked->amount_refunded = $refundAmount ?? $intent->amount;
                $locked->save();

                $this->dispatch(new PaymentRefunded(
                    paymentId: $locked->id,
                    formKey: $locked->form_key,
                    tenantId: $locked->tenant_id,
                    amount: $locked->amount,
                    currency: $locked->currency,
                    status: $locked->status->value,
                    amountRefunded: $locked->amount_refunded,
                ));
            } else {
                $locked->status = PaymentStatus::Canceled;
                $locked->save();
            }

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
     * @return array{orphans: int, refunded: int, synced: int, failed: int}
     */
    public function reconcile(
        ?int $orphanMinutes = null,
        ?string $orphanAction = null,
        ?string $tenantId = null,
        bool $dryRun = false,
        ?int $maxBatches = null,
    ): array {
        if ($maxBatches !== null && $maxBatches < 1) {
            return [
                'orphans' => 0,
                'refunded' => 0,
                'synced' => 0,
                'failed' => 0,
            ];
        }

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
        $failed = 0;
        $orphanBatches = 0;

        $query->chunkById(100, function (Collection $batch) use (
            $action,
            $dryRun,
            $maxBatches,
            &$orphans,
            &$refunded,
            &$failed,
            &$orphanBatches,
        ): bool {
            $orphanBatches++;

            /** @var FormPayment $payment */
            foreach ($batch as $payment) {
                $meta = is_array($payment->metadata) ? $payment->metadata : [];
                if (($meta['orphan_reported'] ?? false) === true && ($action !== 'refund' || ($meta['orphan_refunded'] ?? false) === true)) {
                    continue;
                }

                if ($dryRun) {
                    $orphans++;

                    continue;
                }

                try {
                    if ($action === 'refund' && $payment->gateway_intent_id !== null && ! ($meta['orphan_refunded'] ?? false)) {
                        $claimed = DB::transaction(static function () use ($payment): bool {
                            /** @var FormPayment|null $locked */
                            $locked = FormPayment::query()
                                ->whereKey($payment->id)
                                ->lockForUpdate()
                                ->first();

                            $allowedStatuses = [
                                PaymentStatus::Succeeded,
                                PaymentStatus::RequiresCapture,
                                PaymentStatus::Processing,
                            ];

                            if (
                                $locked === null
                                || $locked->consumed_at !== null
                                || ! in_array($locked->status, $allowedStatuses, true)
                            ) {
                                return false;
                            }

                            $freshMeta = is_array($locked->metadata) ? $locked->metadata : [];
                            if (
                                ($freshMeta['orphan_refunded'] ?? false) === true
                                || ($freshMeta['orphan_refund_in_progress'] ?? false) === true
                                || ($freshMeta['mismatch_refund_in_progress'] ?? false) === true
                                || ($freshMeta['mismatch_refunded'] ?? false) === true
                            ) {
                                return false;
                            }

                            $freshMeta['orphan_refund_in_progress'] = true;
                            $encodedMeta = json_encode($freshMeta, JSON_THROW_ON_ERROR);

                            $affected = DB::table($locked->getTable())
                                ->where('id', $locked->id)
                                ->whereNull('consumed_at')
                                ->update([
                                    'metadata' => $encodedMeta,
                                ]);

                            return $affected === 1;
                        });

                        if (! $claimed) {
                            continue;
                        }

                        $refundAmount = $payment->amount;
                        try {
                            $gateway = $this->payments->driver($payment->gateway);
                            $refund = $gateway->refund($payment->gateway_intent_id, null, "fb_orphan_refund_{$payment->id}");
                            $refundAmount = $refund->amount > 0 ? $refund->amount : $payment->amount;
                        } catch (Throwable $exception) {
                            try {
                                DB::transaction(static function () use ($payment): void {
                                    /** @var FormPayment|null $locked */
                                    $locked = FormPayment::query()
                                        ->whereKey($payment->id)
                                        ->lockForUpdate()
                                        ->first();

                                    if ($locked === null) {
                                        return;
                                    }

                                    $freshMeta = is_array($locked->metadata) ? $locked->metadata : [];
                                    unset($freshMeta['orphan_refund_in_progress']);
                                    $locked->metadata = $freshMeta;
                                    $locked->timestamps = false;
                                    $locked->save();
                                });
                            } catch (Throwable) {
                                // Preserve the original gateway failure for logging and reporting.
                            }

                            throw $exception;
                        }

                        DB::transaction(function () use ($payment, $refundAmount): void {
                            /** @var FormPayment|null $locked */
                            $locked = FormPayment::query()
                                ->whereKey($payment->id)
                                ->lockForUpdate()
                                ->first();

                            if ($locked === null) {
                                return;
                            }

                            $freshMeta = is_array($locked->metadata) ? $locked->metadata : [];
                            unset($freshMeta['orphan_refund_in_progress']);
                            $freshMeta['orphan_refunded'] = true;
                            $freshMeta['orphan_reported'] = true;

                            $locked->status = PaymentStatus::Refunded;
                            $locked->amount_refunded = $refundAmount;
                            $locked->metadata = $freshMeta;
                            $locked->save();

                            $this->dispatch(new PaymentRefunded(
                                paymentId: $locked->id,
                                formKey: $locked->form_key,
                                tenantId: $locked->tenant_id,
                                amount: $locked->amount,
                                currency: $locked->currency,
                                status: $locked->status->value,
                                amountRefunded: $locked->amount_refunded,
                            ));

                            $this->dispatch(new PaymentOrphaned(
                                paymentId: $locked->id,
                                formKey: $locked->form_key,
                                tenantId: $locked->tenant_id,
                                amount: $locked->amount,
                                currency: $locked->currency,
                                status: $locked->status->value,
                                action: 'refund',
                            ));
                        });

                        $orphans++;
                        $refunded++;

                        continue;
                    }

                    $meta['orphan_reported'] = true;
                    $payment->metadata = $meta;
                    // Preserve updated_at so reporting an orphan does not reset its age for future refund runs.
                    $previousTimestamps = $payment->timestamps;
                    $payment->timestamps = false;
                    try {
                        $payment->save();
                    } finally {
                        $payment->timestamps = $previousTimestamps;
                    }

                    $orphans++;
                    $this->dispatch(new PaymentOrphaned(
                        paymentId: $payment->id,
                        formKey: $payment->form_key,
                        tenantId: $payment->tenant_id,
                        amount: $payment->amount,
                        currency: $payment->currency,
                        status: $payment->status->value,
                        action: 'event',
                    ));
                } catch (Throwable $exception) {
                    $failed++;
                    Log::error('Payment orphan reconciliation failed.', [
                        'payment_id' => $payment->id,
                        'form_key' => $payment->form_key,
                        'tenant_id' => $payment->tenant_id,
                        'phase' => 'orphan',
                        'exception_class' => $exception::class,
                    ]);
                }
            }

            return $maxBatches === null || $orphanBatches < $maxBatches;
        }, 'id');

        $creatingQuery = FormPayment::query()
            ->where('status', PaymentStatus::Creating->value)
            ->whereNotNull('gateway_intent_id')
            ->where('updated_at', '<=', $staleCreatingCutoff);

        if ($tenantId !== null) {
            $creatingQuery->forTenant($tenantId);
        }

        $synced = 0;
        if (! $dryRun) {
            $creatingBatches = 0;
            $creatingQuery->chunkById(100, function (Collection $batch) use (
                $maxBatches,
                &$synced,
                &$failed,
                &$creatingBatches,
            ): bool {
                $creatingBatches++;

                /** @var FormPayment $payment */
                foreach ($batch as $payment) {
                    if ($payment->gateway_intent_id === null) {
                        continue;
                    }

                    try {
                        $gateway = $this->payments->driver($payment->gateway);
                        $intent = $gateway->retrieveIntent($payment->gateway_intent_id);
                        $newStatus = PaymentStatus::tryFrom($intent->status);
                        if ($newStatus !== null && $newStatus !== $payment->status && $payment->status->canTransitionTo($newStatus)) {
                            $payment->status = $newStatus;
                            $payment->livemode = $intent->livemode;
                            $payment->last_error_code = $intent->lastErrorCode;
                            $payment->save();
                            $synced++;

                            if ($newStatus === PaymentStatus::Succeeded) {
                                $this->fireSucceededOnce($payment);
                            } elseif ($newStatus === PaymentStatus::Failed) {
                                $this->dispatch(new PaymentFailed(
                                    paymentId: $payment->id,
                                    formKey: $payment->form_key,
                                    tenantId: $payment->tenant_id,
                                    amount: $payment->amount,
                                    currency: $payment->currency,
                                    status: $payment->status->value,
                                    errorCode: $payment->last_error_code,
                                ));
                            }
                        }
                    } catch (Throwable $exception) {
                        $failed++;
                        Log::error('Stale creating payment sync failed.', [
                            'payment_id' => $payment->id,
                            'form_key' => $payment->form_key,
                            'tenant_id' => $payment->tenant_id,
                            'phase' => 'stale_creating',
                            'exception_class' => $exception::class,
                        ]);
                    }
                }

                return $maxBatches === null || $creatingBatches < $maxBatches;
            }, 'id');
        }

        return [
            'orphans' => $orphans,
            'refunded' => $refunded,
            'synced' => $synced,
            'failed' => $failed,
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
