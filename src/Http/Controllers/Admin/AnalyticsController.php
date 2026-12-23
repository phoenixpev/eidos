<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Eidos\Forms\Analytics\AnalyticsManager;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Experiments\ExperimentsManager;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AnalyticsController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly AnalyticsManager $analytics,
        private readonly ExperimentsManager $experiments,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function show(Request $request, string $formKey): Response
    {
        if (! $this->isDomainEnabled('form-builder.analytics.enabled')) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Analytics is disabled.', Response::HTTP_NOT_FOUND);
        }

        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.analytics.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;
        $range = $this->parseDateRange($request);
        if ($range instanceof JsonResponse) {
            return $range;
        }

        [$from, $to] = $range;
        $builder = $this->analytics->for($formKey)
            ->between($from, $to)
            ->tenant($tenantId);

        $rawVersion = $request->query('version');
        if ($rawVersion === 'all') {
            $builder->allVersions();
        } elseif (is_string($rawVersion) && ctype_digit(trim($rawVersion)) && (int) trim($rawVersion) >= 1) {
            $builder->version((int) trim($rawVersion));
        }

        $experimentKey = $request->query('experiment');
        $variant = $request->query('variant');
        if (is_string($experimentKey) && trim($experimentKey) !== '' && is_string($variant) && trim($variant) !== '') {
            $builder->variant(trim($experimentKey), trim($variant));
        }

        $report = $builder->toReport()->toArray();

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return new JsonResponse($report, Response::HTTP_OK, self::SECURITY_HEADERS);
        }

        $response = Inertia::render('FormBuilder/Analytics/Show', [
            'report' => $report,
        ])->toResponse($request);

        foreach (self::SECURITY_HEADERS as $header => $value) {
            $response->headers->set($header, $value);
        }

        return $response;
    }

    public function exportCsv(Request $request, string $formKey): StreamedResponse|JsonResponse
    {
        if (! $this->isDomainEnabled('form-builder.analytics.enabled')) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Analytics is disabled.', Response::HTTP_NOT_FOUND);
        }

        $authorized = $this->authorizeAndScope($request, 'export', 'form-builder.analytics.export');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;
        $range = $this->parseDateRange($request);
        if ($range instanceof JsonResponse) {
            return $range;
        }

        [$from, $to] = $range;
        $builder = $this->analytics->for($formKey)
            ->between($from, $to)
            ->tenant($tenantId);

        $rawVersion = $request->query('version');
        if ($rawVersion === 'all') {
            $builder->allVersions();
        } elseif (is_string($rawVersion) && ctype_digit(trim($rawVersion)) && (int) trim($rawVersion) >= 1) {
            $builder->version((int) trim($rawVersion));
        }

        $experimentKey = $request->query('experiment');
        $variant = $request->query('variant');
        if (is_string($experimentKey) && trim($experimentKey) !== '' && is_string($variant) && trim($variant) !== '') {
            $builder->variant(trim($experimentKey), trim($variant));
        }

        $csv = $builder->toCsv();
        $safeFormKey = preg_replace('/[^A-Za-z0-9._-]+/', '-', $formKey);
        $filename = trim(is_string($safeFormKey) ? $safeFormKey : 'form', '.-').'-analytics.csv';

        return new StreamedResponse(
            static function () use ($csv): void {
                echo $csv;
            },
            Response::HTTP_OK,
            [
                ...self::SECURITY_HEADERS,
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ],
        );
    }

    public function experiment(Request $request, string $formKey, string $key): Response
    {
        if (! $this->isDomainEnabled('form-builder.experiments.enabled')) {
            return $this->errorResponse(FormErrorCode::FormNotFound, 'Experiments are disabled.', Response::HTTP_NOT_FOUND);
        }

        $authorized = $this->authorizeAndScope($request, 'view', 'form-builder.analytics.view');
        if ($authorized instanceof JsonResponse) {
            return $authorized;
        }

        [, $tenantId] = $authorized;
        $range = $this->parseDateRange($request);
        if ($range instanceof JsonResponse) {
            return $range;
        }

        [$from, $to] = $range;
        $builder = $this->experiments->report($key)
            ->for($formKey)
            ->between($from, $to)
            ->tenant($tenantId);

        $rawVersion = $request->query('version');
        if (is_string($rawVersion) && ctype_digit(trim($rawVersion)) && (int) trim($rawVersion) >= 1) {
            $builder->version((int) trim($rawVersion));
        }

        $report = $builder->build();
        $hasDefinition = $this->experiments->definition($formKey, $key) !== null;
        if (! $hasDefinition && $report->variants() === []) {
            return $this->errorResponse(
                FormErrorCode::RecordNotFound,
                'The requested experiment could not be found.',
                Response::HTTP_NOT_FOUND,
            );
        }

        $payload = $report->toArray();

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return new JsonResponse($payload, Response::HTTP_OK, self::SECURITY_HEADERS);
        }

        $response = Inertia::render('FormBuilder/Analytics/Experiment', [
            'report' => $payload,
        ])->toResponse($request);

        foreach (self::SECURITY_HEADERS as $header => $value) {
            $response->headers->set($header, $value);
        }

        return $response;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|JsonResponse
     */
    private function parseDateRange(Request $request): array|JsonResponse
    {
        $defaultTo = CarbonImmutable::now('UTC')->startOfDay();
        $defaultFrom = $defaultTo->subDays(30);

        $rawFrom = $request->query('from');
        $rawTo = $request->query('to');

        $from = $this->parseOptionalDate($rawFrom) ?? $defaultFrom;
        $to = $this->parseOptionalDate($rawTo) ?? $defaultTo;

        if ($rawFrom !== null && $rawFrom !== '' && $this->parseOptionalDate($rawFrom) === null) {
            return $this->errorResponse(
                FormErrorCode::InvalidPayload,
                'The from query parameter must be a valid Y-m-d date.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if ($rawTo !== null && $rawTo !== '' && $this->parseOptionalDate($rawTo) === null) {
            return $this->errorResponse(
                FormErrorCode::InvalidPayload,
                'The to query parameter must be a valid Y-m-d date.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if ($from->greaterThan($to)) {
            return $this->errorResponse(
                FormErrorCode::InvalidPayload,
                'The from date must be earlier than or equal to the to date.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        return [$from, $to];
    }

    private function parseOptionalDate(mixed $raw): ?CarbonImmutable
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $trimmed = trim($raw);
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $trimmed, $matches) !== 1) {
            return null;
        }

        if (! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $trimmed, 'UTC');

        return $parsed instanceof CarbonImmutable ? $parsed : null;
    }

    /**
     * @return array{0: Authenticatable, 1: string|null}|JsonResponse
     */
    private function authorizeAndScope(Request $request, string $abilityKey, string $defaultAbility): array|JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->errorResponse(FormErrorCode::Unauthenticated, 'Authentication is required.', Response::HTTP_UNAUTHORIZED);
        }

        $ability = $this->resolveAbility($abilityKey, $defaultAbility);
        if (! Gate::forUser($user)->allows($ability)) {
            return new JsonResponse([
                'error' => FormErrorCode::MissingAbility->value,
                'code' => FormErrorCode::MissingAbility->value,
                'message' => 'You do not have permission to view analytics data.',
                'details' => ['ability' => $ability],
            ], Response::HTTP_FORBIDDEN, self::SECURITY_HEADERS);
        }

        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return [$user, $tenantId];
    }

    private function isDomainEnabled(string $configKey): bool
    {
        return $this->container->bound('config')
            && $this->container->make('config')->get($configKey, false) === true;
    }

    private function resolveAbility(string $key, string $default): string
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $configured = $this->container->make('config')->get("form-builder.admin.abilities.analytics.{$key}", $default);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : $default;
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
