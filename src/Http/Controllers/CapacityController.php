<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Capacity\CapacityService;
use Eidos\Forms\Capacity\CapacitySnapshot;
use Eidos\Forms\Capacity\CapacityState;
use Eidos\Forms\Capacity\ClaimantRef;
use Eidos\Forms\Capacity\FullBehavior;
use Eidos\Forms\Capacity\Models\FormCapacityClaim;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\Exceptions\CapacityExhaustedException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CapacityController
{
    public function __construct(
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
        private readonly CapacityService $capacity,
    ) {}

    public function index(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $validator = $this->validatorFactory->make($request->query(), [
            'fields' => ['nullable', 'array', 'max:100'],
            'fields.*' => ['string', 'max:191'],
        ]);

        if ($validator->fails()) {
            return $this->withServerTime(new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422));
        }

        $validated = $validator->validated();
        /** @var array<string, true>|null $requestedFilter */
        $requestedFilter = null;
        if (isset($validated['fields']) && is_array($validated['fields'])) {
            $requestedFilter = [];
            foreach ($validated['fields'] as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    $trimmed = trim($entry);
                    $requestedFilter[$trimmed] = true;
                    $requestedFilter[$this->normalizeFieldPath($trimmed)] = true;
                }
            }
        }

        $tenantId = TenantContext::normalize($context->tenantId);
        $authContext = $this->buildAuthContext($request, $form, $context);
        $fields = $this->collectCapacityFields($form->resolvedSchema(), $authContext, requireEditable: false);

        /** @var array<string, array<string, array{state: string, remaining: int|null}>> $payloadFields */
        $payloadFields = [];
        foreach ($fields as $path => $field) {
            if ($requestedFilter !== null && ! isset($requestedFilter[$path])) {
                continue;
            }

            $snapshots = $this->capacity->snapshotField(
                field: $field,
                formKey: $context->formId,
                fieldPath: $path,
                tenantId: $tenantId,
                state: [],
                context: $authContext,
            );
            $threshold = $this->capacity->showRemainingBelow($field);
            $optionPayload = [];

            foreach ($snapshots as $optionValue => $snapshot) {
                $refined = $this->refineSnapshotForField($snapshot, $field, $threshold);
                $optionPayload[(string) $optionValue] = $refined->toPublicArray($threshold);
            }

            $payloadFields[$path] = $optionPayload;
        }

        $now = CarbonImmutable::now('UTC');

        return $this->withServerTime(new JsonResponse([
            'fields' => $payloadFields,
            'serverNow' => $now->format('Y-m-d\TH:i:s.v\Z'),
        ], 200), $now);
    }

    public function storeHold(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;
        $validator = $this->validatorFactory->make($request->all(), [
            'field' => ['required', 'string', 'max:191'],
            'value' => [
                'required',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if ((! is_int($value) && ! is_string($value)) || $value === '') {
                        $fail('The selected option value must be a non-empty string or integer.');
                    }
                },
            ],
            'quantity' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->withServerTime(new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422));
        }

        $validated = $validator->validated();
        $rawField = is_string($validated['field'] ?? null) ? trim($validated['field']) : '';
        $normalizedField = $this->normalizeFieldPath($rawField);
        $rawOptionValue = $validated['value'] ?? null;
        if ((! is_int($rawOptionValue) && ! is_string($rawOptionValue)) || $rawOptionValue === '') {
            return $this->withServerTime(new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The selected option value must be a non-empty string or integer.',
            ], 422));
        }
        $optionValue = $rawOptionValue;
        $quantity = isset($validated['quantity']) && is_numeric($validated['quantity']) ? (int) $validated['quantity'] : 1;

        $authContext = $this->buildAuthContext($request, $form, $context);
        $fields = $this->collectCapacityFields($form->resolvedSchema(), $authContext, requireEditable: true);
        $field = $fields[$rawField] ?? $fields[$normalizedField] ?? null;

        if (! $field instanceof AbstractOptionField) {
            return $this->withServerTime(new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The specified field does not support capacity holds.',
            ], 422));
        }

        $canonicalPath = isset($fields[$rawField]) ? $rawField : $normalizedField;

        if ($field->getHoldMinutes() === null) {
            return $this->withServerTime(new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'Holds are not enabled for this field.',
            ], 422));
        }

        $quantityConfig = $field->getQuantityFrom();
        $maxQuantity = $quantityConfig !== null ? $quantityConfig['max'] : 1;
        if ($quantity < 1 || $quantity > $maxQuantity) {
            return $this->withServerTime(new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => "The quantity must be between 1 and {$maxQuantity}.",
            ], 422));
        }

        $tenantId = TenantContext::normalize($context->tenantId);
        if (! $this->isValidOptionValue($field, $optionValue, $request, $context, $canonicalPath, $tenantId, $authContext)) {
            return $this->withServerTime(new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The selected option value is not valid.',
            ], 422));
        }

        $claimant = ClaimantRef::forSession($context->ownerKey, $context->idempotencyKey, $canonicalPath);

        try {
            $claim = $this->capacity->createHold(
                field: $field,
                formKey: $context->formId,
                fieldPath: $canonicalPath,
                optionValue: $optionValue,
                quantity: $quantity,
                claimant: $claimant,
                tenantId: $tenantId,
            );
        } catch (CapacityExhaustedException $exception) {
            $waitlistAvailable = $this->resolveWaitlistAvailability(
                field: $field,
                formKey: $context->formId,
                fieldPath: $canonicalPath,
                optionValue: $optionValue,
                quantity: $quantity,
                tenantId: $tenantId,
                authContext: $authContext,
                fallback: $exception->waitlistAvailable,
            );

            return $this->withServerTime(new JsonResponse([
                'error' => FormErrorCode::CapacityFull->value,
                'code' => FormErrorCode::CapacityFull->value,
                'message' => $exception->getMessage(),
                'waitlist' => $waitlistAvailable,
                'details' => [
                    'waitlist' => $waitlistAvailable,
                ],
            ], 409));
        }

        // Release any prior active hold for this same field (different option pool) only after the new hold succeeds.
        $this->releaseSiblingFieldHolds($claimant->ref, $claim->id, $tenantId);

        $threshold = $this->capacity->showRemainingBelow($field);
        $snapshots = $this->capacity->snapshotField(
            field: $field,
            formKey: $context->formId,
            fieldPath: $canonicalPath,
            tenantId: $tenantId,
            state: [],
            context: $authContext,
        );
        $snapshot = $snapshots[$optionValue] ?? $snapshots[(string) $optionValue] ?? null;
        $publicSnapshot = $snapshot !== null
            ? $this->refineSnapshotForField($snapshot, $field, $threshold)->toPublicArray($threshold)
            : ['state' => CapacityState::Available->value, 'remaining' => null];

        return $this->withServerTime(new JsonResponse([
            'holdToken' => $claim->holdToken,
            'expiresAt' => $claim->expiresAt,
            'field' => $rawField,
            'value' => $optionValue,
            'state' => $publicSnapshot['state'],
            'remaining' => $publicSnapshot['remaining'],
        ], 201));
    }

    public function destroyHold(Request $request, string $formKey, string $holdToken): Response
    {
        $resolved = $this->resolveContextAndForm($request);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        $trimmedToken = trim($holdToken);
        if ($trimmedToken === '' || strlen($trimmedToken) > 128) {
            return $this->holdNotFoundResponse();
        }

        [$context, $form] = $resolved;
        $authContext = $this->buildAuthContext($request, $form, $context);
        $fields = $this->collectCapacityFields($form->resolvedSchema(), $authContext, requireEditable: false);

        $released = false;
        foreach (array_keys($fields) as $fieldPath) {
            $expectedRef = ClaimantRef::forSession($context->ownerKey, $context->idempotencyKey, $fieldPath)->ref;
            if ($this->capacity->releaseHoldByToken($trimmedToken, $expectedRef, 'manual')) {
                $released = true;
                break;
            }
        }

        // Return an identical 404 for unknown, expired, foreign-owner, or foreign-tenant tokens.
        if (! $released) {
            return $this->holdNotFoundResponse();
        }

        $response = new Response('', 204);
        $response->headers->set('X-Form-Server-Time', CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z'));

        return $response;
    }

    private function releaseSiblingFieldHolds(string $claimantRef, string $keepClaimId, ?string $tenantId): void
    {
        $query = FormCapacityClaim::query()
            ->select(['id'])
            ->where('claimant_ref', $claimantRef)
            ->where('status', 'held')
            ->whereNotNull('active')
            ->where('id', '!=', $keepClaimId);

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        } else {
            $query->whereNull('tenant_id');
        }

        $store = $this->capacity->store();
        foreach ($query->pluck('id') as $oldClaimId) {
            if (is_string($oldClaimId) && $oldClaimId !== '') {
                $store->release($oldClaimId, 'changed');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $authContext
     */
    private function isValidOptionValue(
        AbstractOptionField $field,
        string|int $optionValue,
        Request $request,
        ContextTokenPayload $context,
        string $fieldPath,
        ?string $tenantId,
        array $authContext,
    ): bool {
        $valueStr = (string) $optionValue;

        $allowOther = $field->getAllowOther();
        if ($allowOther !== null && $valueStr === $allowOther['sentinel']) {
            return false;
        }

        $provider = $field->getOptionProvider();
        if ($provider !== null) {
            $instance = $provider instanceof OptionProviderContract
                ? $provider
                : $this->container->make($provider);

            if (! $instance instanceof OptionProviderContract) {
                return false;
            }

            $user = $request->user();
            $optionContext = new OptionContext(
                formId: $context->formId,
                fieldPath: $fieldPath,
                ownerKey: $context->ownerKey,
                subjectId: $context->subjectId,
                tenantId: $tenantId,
                user: $user instanceof Authenticatable ? $user : null,
                locale: $this->resolveLocale($request),
            );

            return $instance->validateValues([$optionValue], $optionContext);
        }

        $options = $field->getOptions();
        if ($options !== []) {
            foreach ($options as $item) {
                if ((string) $item->value === $valueStr) {
                    return ! $item->disabled;
                }
            }

            return false;
        }

        $capacities = $this->capacity->resolveCapacities($field, $context->formId, $fieldPath, $tenantId, [], $authContext);

        return array_key_exists($valueStr, $capacities) || array_key_exists($optionValue, $capacities);
    }

    /**
     * @param  array<string, mixed>  $authContext
     */
    private function resolveWaitlistAvailability(
        AbstractOptionField $field,
        string $formKey,
        string $fieldPath,
        string|int $optionValue,
        int $quantity,
        ?string $tenantId,
        array $authContext,
        bool $fallback,
    ): bool {
        if ($field->getWhenFullBehavior() !== FullBehavior::Waitlist) {
            return $fallback;
        }

        $maxWaitlist = $field->getMaxWaitlist();
        if ($maxWaitlist === null) {
            return true;
        }

        $snapshots = $this->capacity->snapshotField($field, $formKey, $fieldPath, $tenantId, [], $authContext);
        $snap = $snapshots[$optionValue] ?? $snapshots[(string) $optionValue] ?? null;

        return (($snap->waitlisted ?? 0) + $quantity) <= $maxWaitlist;
    }

    private function refineSnapshotForField(CapacitySnapshot $snapshot, AbstractOptionField $field, int $threshold): CapacitySnapshot
    {
        if (
            $field->getWhenFullBehavior() !== FullBehavior::Waitlist
            || $snapshot->state !== CapacityState::Full
            || $snapshot->capacity === null
            || $snapshot->remaining !== 0
        ) {
            return $snapshot;
        }

        return CapacitySnapshot::fromCounts(
            capacity: $snapshot->capacity,
            confirmed: $snapshot->confirmed,
            held: $snapshot->held,
            waitlisted: $snapshot->waitlisted,
            lowThreshold: $threshold,
            waitlistEnabled: true,
            maxWaitlist: $field->getMaxWaitlist(),
        );
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array<string, AbstractOptionField>
     */
    private function collectCapacityFields(array $nodes, array $authContext, bool $requireEditable): array
    {
        /** @var array<string, AbstractOptionField> $collected */
        $collected = [];
        $this->walkCapacityFields($nodes, $authContext, null, false, false, $requireEditable, $collected);

        return $collected;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, AbstractOptionField>  $collected
     */
    private function walkCapacityFields(
        array $nodes,
        array $authContext,
        ?string $prefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $requireEditable,
        array &$collected,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);

            if ($node instanceof ContainerContract) {
                $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);

                if ($node instanceof BlockBuilder) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    $dataKey = $node->getDataKey();

                    foreach ($node->getBlocks() as $block) {
                        $this->walkCapacityFields(
                            nodes: $block->getSchema(),
                            authContext: $authContext,
                            prefix: "{$containerPath}.{$block->getType()}.{$dataKey}",
                            ancestorCannotSee: $cannotSee || ! $block->canBeSeen($authContext),
                            ancestorCannotEdit: $cannotEdit,
                            requireEditable: $requireEditable,
                            collected: $collected,
                        );
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    $this->walkCapacityFields(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        authContext: $authContext,
                        prefix: $containerPath,
                        ancestorCannotSee: $cannotSee,
                        ancestorCannotEdit: $cannotEdit,
                        requireEditable: $requireEditable,
                        collected: $collected,
                    );

                    continue;
                }

                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->walkCapacityFields(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    prefix: $nextPrefix,
                    ancestorCannotSee: $cannotSee,
                    ancestorCannotEdit: $cannotEdit,
                    requireEditable: $requireEditable,
                    collected: $collected,
                );

                continue;
            }

            if (! $node instanceof AbstractOptionField || ! $node->hasCapacity()) {
                continue;
            }

            $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);
            if ($cannotSee || ($requireEditable && $cannotEdit)) {
                continue;
            }

            $trackingPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            if ($trackingPath !== '') {
                $collected[$trackingPath] = $node;
            }
        }
    }

    /**
     * @return array{0: ContextTokenPayload, 1: AbstractForm}|null
     */
    private function resolveContextAndForm(Request $request): ?array
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload) {
            return null;
        }

        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if (! $form instanceof AbstractForm) {
            $resolved = $this->container->make($context->formClass);
            if (! $resolved instanceof AbstractForm) {
                return null;
            }

            $form = $resolved;
        }

        if (
            $form->getRecord() === null
            && $context->subjectType !== null
            && $context->subjectId !== null
            && class_exists($context->subjectType)
            && is_subclass_of($context->subjectType, Model::class)
        ) {
            /** @var class-string<Model> $subjectClass */
            $subjectClass = $context->subjectType;
            $record = $subjectClass::query()->find($context->subjectId);
            if ($record instanceof Model) {
                $form->forRecord($record);
            }
        }

        return [$context, $form];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAuthContext(Request $request, AbstractForm $form, ContextTokenPayload $context): array
    {
        return [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
            'tenantId' => $context->tenantId,
        ];
    }

    private function normalizeFieldPath(string $field): string
    {
        return preg_replace('/\.\d+\./', '.', $field) ?? $field;
    }

    private function resolveLocale(Request $request): ?string
    {
        $headerLocale = $request->header('X-Form-Locale');
        if (is_string($headerLocale)) {
            $candidate = trim($headerLocale);
            if ($candidate !== '' && preg_match('/^[A-Za-z]{2,8}(?:[_-][A-Za-z0-9]{1,8}){0,3}\z/', $candidate) === 1) {
                return $candidate;
            }
        }

        $fallback = trim(app()->getLocale());

        return $fallback !== '' ? $fallback : null;
    }

    private function invalidContextResponse(): JsonResponse
    {
        return $this->withServerTime(new JsonResponse([
            'error' => InvalidContextTokenException::ERROR_CODE,
            'code' => InvalidContextTokenException::ERROR_CODE,
            'message' => 'The form context token is invalid or has expired.',
        ], InvalidContextTokenException::STATUS_CODE));
    }

    private function holdNotFoundResponse(): JsonResponse
    {
        return $this->withServerTime(new JsonResponse([
            'error' => FormErrorCode::RecordNotFound->value,
            'code' => FormErrorCode::RecordNotFound->value,
            'message' => 'Hold not found.',
        ], 404));
    }

    private function withServerTime(JsonResponse $response, ?CarbonImmutable $now = null): JsonResponse
    {
        $timestamp = ($now ?? CarbonImmutable::now('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        $response->headers->set('X-Form-Server-Time', $timestamp);

        return $response;
    }
}
