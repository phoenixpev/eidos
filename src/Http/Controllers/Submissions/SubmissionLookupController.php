<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Submissions;

use Eidos\Forms\Events\Submissions\SubmissionLinkRequested;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class SubmissionLookupController
{
    public const string DEFAULT_RESPONSE_MESSAGE = "If the details match a submission, we've emailed a link.";

    public const int DEFAULT_MIN_RESPONSE_MS = 50;

    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly FormBuilderRegistry $registry,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function create(Request $request, string $formKey): Response
    {
        if (! $this->registry->hasForm($formKey)) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'The requested form could not be found.', 404);
        }

        $form = $this->registry->resolve($formKey);
        if (! $this->isLookupEnabled($form->getConfig())) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Submission lookup is not enabled for this form.', 404);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $now = Carbon::now('UTC')->getTimestamp();
        $ttlMinutes = $this->readPositiveIntConfig('form-builder.security.context_ttl_minutes', 240);
        $token = ContextSigner::issue(new ContextTokenPayload(
            v: 1,
            purpose: 'submission_lookup',
            formClass: $form::class,
            formId: $formKey,
            version: $form->version(),
            subjectType: null,
            subjectId: null,
            tenantId: $tenantId,
            ownerKey: ContextSigner::resolveOwnerKey($request),
            idempotencyKey: Str::orderedUuid()->toString(),
            optimisticLockHash: null,
            allowedProviders: [],
            allowedUploads: [],
            issuedAt: $now,
            expiresAt: $now + ($ttlMinutes * 60),
            meta: ['purpose' => 'submission_lookup'],
        ));

        $props = [
            'formKey' => $formKey,
            'contextToken' => $token,
        ];

        if (($request->expectsJson() && ! $request->headers->has('X-Inertia')) || ! class_exists(Inertia::class)) {
            return new JsonResponse($props, 200, self::SECURITY_HEADERS);
        }

        $response = Inertia::render('FormBuilder/Submission/Lookup', $props)->toResponse($request);
        $response->headers->add(self::SECURITY_HEADERS);

        return $response;
    }

    /**
     * Always returns HTTP 202 with an identical body and constant-time padding to prevent oracle leaks.
     */
    public function store(Request $request, string $formKey): JsonResponse
    {
        $startedAtNs = hrtime(true);

        $validator = $this->validatorFactory->make($request->all(), [
            'reference' => ['required', 'string', 'max:64'],
            'email' => ['required', 'string', 'email', 'max:320'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given data was invalid.',
                'details' => ['errors' => $validator->errors()->toArray()],
            ], 422, self::SECURITY_HEADERS);
        }

        if (! $this->registry->hasForm($formKey)) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'The requested form could not be found.', 404);
        }

        $tenantId = null;
        $tenantValid = true;
        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException) {
            $tenantValid = false;
        }

        if ($tenantValid) {
            $form = $this->registry->resolve($formKey);
            if ($this->isLookupEnabled($form->getConfig())) {
                $rawReference = $request->string('reference')->toString();
                $rawEmail = $request->string('email')->toString();
                $this->attemptMatchAndNotify($formKey, $tenantId, $rawReference, $rawEmail);
            }
        }

        $this->padResponseTime($startedAtNs);

        return new JsonResponse([
            'message' => self::DEFAULT_RESPONSE_MESSAGE,
        ], Response::HTTP_ACCEPTED, self::SECURITY_HEADERS);
    }

    private function attemptMatchAndNotify(string $formKey, ?string $tenantId, string $rawReference, string $rawEmail): void
    {
        $normalizedRef = strtoupper(preg_replace('/\s+/', '', trim($rawReference)) ?? '');
        $normalizedEmail = Str::lower(trim($rawEmail));

        $blindKey = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);
        $providedHash = hash_hmac('sha256', 'type:guest_email:'.$normalizedEmail, $blindKey);
        $dummyHash = hash_hmac('sha256', 'type:guest_email:__miss__', $blindKey);

        if ($normalizedRef === '' || $normalizedEmail === '') {
            // Constant-time dummy comparison to avoid email-lookup timing oracle.
            if (hash_equals($dummyHash, $providedHash)) {
                return;
            }

            return;
        }

        $query = FormSubmission::query()
            ->withoutGlobalScope('tenant')
            ->where('form_key', $formKey)
            ->where('reference', $normalizedRef);

        if ($tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $tenantId);
        }

        $submission = $query->first();
        if (! $submission instanceof FormSubmission) {
            // Constant-time dummy comparison to avoid email-lookup timing oracle.
            if (hash_equals($dummyHash, $providedHash)) {
                return;
            }

            return;
        }

        $expectedHash = $this->resolveStoredEmailHash($submission, $blindKey) ?? $dummyHash;
        $matches = hash_equals($expectedHash, $providedHash);
        if (! $matches) {
            return;
        }

        if ($this->hitReferenceRateLimit($tenantId, $formKey, $submission->reference)) {
            return;
        }

        if ($this->container->bound(Dispatcher::class)) {
            $this->container->make(Dispatcher::class)->dispatch(new SubmissionLinkRequested($submission));
        }
    }

    private function resolveStoredEmailHash(FormSubmission $submission, string $blindKey): ?string
    {
        if (is_string($submission->guest_email_hash) && $submission->guest_email_hash !== '') {
            return $submission->guest_email_hash;
        }

        if ($submission->submitter_type !== null && $submission->submitter_id !== null && class_exists($submission->submitter_type) && is_subclass_of($submission->submitter_type, Model::class)) {
            /** @var class-string<Model> $submitterClass */
            $submitterClass = $submission->submitter_type;
            $submitter = $submitterClass::query()->find($submission->submitter_id);
            if ($submitter instanceof Model) {
                $email = $submitter->getAttribute('email');
                if (is_string($email) && trim($email) !== '') {
                    return hash_hmac('sha256', 'type:guest_email:'.Str::lower(trim($email)), $blindKey);
                }
            }
        }

        return null;
    }

    /**
     * Silent per-reference limiter (`submissions.lookup.rate_limit_reference`, default `'3,60'`).
     * Returns true when the cap is exceeded and the email should be silently suppressed.
     */
    private function hitReferenceRateLimit(?string $tenantId, string $formKey, string $reference): bool
    {
        if (! $this->container->bound(RateLimiter::class)) {
            return false;
        }

        $rawSpec = $this->container->bound('config')
            ? $this->container->make('config')->get('form-builder.submissions.lookup.rate_limit_reference', '3,60')
            : '3,60';

        $spec = is_string($rawSpec) ? trim($rawSpec) : '3,60';
        $parts = explode(',', $spec);
        $maxAttempts = is_numeric(trim($parts[0])) ? max(1, (int) trim($parts[0])) : 3;
        $decayMinutes = isset($parts[1]) && is_numeric(trim($parts[1])) ? max(1, (int) trim($parts[1])) : 60;

        $limiter = $this->container->make(RateLimiter::class);
        $key = 'fb:sub-lookup:'.hash('sha256', ($tenantId ?? '').'|'.$formKey.'|'.$reference);

        if ($limiter->tooManyAttempts($key, $maxAttempts)) {
            return true;
        }

        $limiter->hit($key, $decayMinutes * 60);

        return false;
    }

    private function padResponseTime(int|float $startedAtNs): void
    {
        $targetMs = $this->readNonNegativeIntConfig('form-builder.submissions.lookup.min_response_ms', self::DEFAULT_MIN_RESPONSE_MS);
        if ($targetMs <= 0) {
            return;
        }

        $elapsedNs = hrtime(true) - $startedAtNs;
        $targetNs = $targetMs * 1_000_000;
        if ($elapsedNs >= $targetNs) {
            return;
        }

        $remainingUs = (int) ceil(($targetNs - $elapsedNs) / 1000);
        if ($remainingUs > 0) {
            usleep($remainingUs);
        }
    }

    private function isLookupEnabled(object $config): bool
    {
        if (! $this->container->bound('config') || $this->container->make('config')->get('form-builder.submissions.lookup.enabled', false) !== true) {
            return false;
        }

        if (method_exists($config, 'isSubmissionLookupEnabled')) {
            return (bool) $config->isSubmissionLookupEnabled();
        }

        return true;
    }

    private function readPositiveIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $raw = $this->container->make('config')->get($key, $default);

        return is_int($raw) && $raw >= 1 ? $raw : (is_numeric($raw) && (int) $raw >= 1 ? (int) $raw : $default);
    }

    private function readNonNegativeIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $raw = $this->container->make('config')->get($key, $default);

        return is_int($raw) && $raw >= 0 ? $raw : (is_numeric($raw) && (int) $raw >= 0 ? (int) $raw : $default);
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'error' => $code->value,
            'code' => $code->value,
            'message' => $message,
        ], $status, self::SECURITY_HEADERS);
    }
}
