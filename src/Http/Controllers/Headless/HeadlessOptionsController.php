<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Headless;

use Eidos\Forms\Contracts\CacheableOptionProvider;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\DataProviders\SelectedHydrator;
use Eidos\Forms\Enums\CacheVisibility;
use Eidos\Forms\Events\Observability\OptionsResolved;
use Eidos\Forms\Headless\HeadlessErrorResponse;
use Eidos\Forms\Headless\HeadlessRequestGuard;
use Eidos\Forms\Headless\HeadlessSchemaFormat;
use Eidos\Forms\Observability\SpanAttributeSanitizer;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HeadlessOptionsController
{
    public function __construct(
        private readonly HeadlessRequestGuard $guard,
        private readonly Container $container,
    ) {}

    public function __invoke(Request $request, string $formKey, string $field): JsonResponse
    {
        $prepared = $this->guard->prepare(
            request: $request,
            formKey: $formKey,
            requireContextToken: true,
            checkPayloadSize: true,
        );

        if ($prepared instanceof JsonResponse) {
            return $prepared;
        }

        $schemaFormat = $prepared['schemaFormat'];
        $context = $prepared['context'];
        $user = $prepared['user'];

        if (! $context instanceof ContextTokenPayload) {
            return HeadlessErrorResponse::make(
                FormErrorCode::InvalidContextToken,
                'A valid X-Form-Context header is required.',
                403,
                schemaFormat: $schemaFormat,
            );
        }

        $decoded = $this->guard->decodeJsonObject($request, $schemaFormat);
        if ($decoded instanceof JsonResponse) {
            return $decoded;
        }

        $normalizedField = preg_replace('/\.\d+\./', '.', $field) ?? $field;
        $providerClass = $context->allowedProviders[$field]
            ?? $context->allowedProviders[$normalizedField]
            ?? null;

        if ($providerClass === null) {
            return HeadlessErrorResponse::make(
                FormErrorCode::UnknownField,
                'The requested option field could not be found.',
                404,
                schemaFormat: $schemaFormat,
            );
        }

        $provider = $this->container->make($providerClass);
        if (! $provider instanceof OptionProviderContract) {
            return HeadlessErrorResponse::make(
                FormErrorCode::UnknownField,
                'The requested option field could not be found.',
                404,
                schemaFormat: $schemaFormat,
            );
        }

        $search = is_string($decoded['search'] ?? null) ? mb_substr($decoded['search'], 0, 255, 'UTF-8') : '';
        $page = is_numeric($decoded['page'] ?? null) ? max(1, min(10000, (int) $decoded['page'])) : 1;
        $perPage = is_numeric($decoded['perPage'] ?? null) ? max(1, min(100, (int) $decoded['perPage'])) : 20;
        $rawDeps = $decoded['dependencies'] ?? [];
        /** @var array<string, mixed> $dependencies */
        $dependencies = [];
        if (is_array($rawDeps)) {
            foreach ($rawDeps as $key => $val) {
                if (is_string($key)) {
                    $dependencies[$key] = $val;
                }
            }
        }

        /** @var list<int|string> $selected */
        $selected = [];
        if (isset($decoded['selected']) && is_array($decoded['selected'])) {
            foreach ($decoded['selected'] as $value) {
                if ((is_int($value) || is_string($value)) && $value !== '') {
                    $selected[] = $value;
                }
            }
        }

        $headerLocale = $request->header('X-Form-Locale');
        $locale = is_string($headerLocale) && preg_match('/\A[A-Za-z]{2,8}(?:[_-][A-Za-z0-9]{1,8}){0,3}\z/', trim($headerLocale)) === 1
            ? trim($headerLocale)
            : null;

        $optionContext = new OptionContext(
            formId: $context->formId,
            fieldPath: $normalizedField,
            ownerKey: $context->ownerKey,
            subjectId: $context->subjectId,
            dependencies: $dependencies,
            tenantId: $context->tenantId,
            user: $user,
            meta: [],
            locale: $locale,
        );

        $query = new OptionQuery(
            search: $search,
            page: $page,
            perPage: $perPage,
            dependencies: $dependencies,
            selected: $selected,
            context: $optionContext,
            locale: $locale,
        );

        $ifNoneMatch = is_string($decoded['ifNoneMatch'] ?? null) ? $decoded['ifNoneMatch'] : null;
        $userId = $user?->getAuthIdentifier();
        $normalizedUserId = is_int($userId) || is_string($userId) ? $userId : null;
        $visibility = $provider instanceof CacheableOptionProvider
            ? $provider->cacheVisibility()
            : CacheVisibility::Private;

        $startedAt = hrtime(true);

        if ($provider instanceof CacheableOptionProvider) {
            $providerStamp = $provider->etag($query);
            if ($providerStamp !== null) {
                $etag = SelectedHydrator::computeEtag(
                    provider: $provider,
                    query: $query,
                    versionOrBodyHash: $providerStamp,
                    locale: $locale,
                    tenantId: $context->tenantId,
                    visibility: $visibility,
                    userId: $normalizedUserId,
                );

                if (SelectedHydrator::etagMatches($ifNoneMatch, $etag)) {
                    $this->dispatchResolved($context->formId, $normalizedField, $provider::class, 0, 0, 'not_modified');

                    return new JsonResponse(
                        ['notModified' => true, 'etag' => $etag],
                        200,
                        [
                            HeadlessSchemaFormat::HEADER => (string) $schemaFormat,
                            'ETag' => $etag,
                            'Cache-Control' => 'private, no-cache',
                        ],
                    );
                }
            }
        }

        $collection = $provider->search($query);
        $resolvedSelected = $selected !== [] ? $provider->resolveSelected($selected, $optionContext) : [];
        $durationMs = max(0, intdiv(hrtime(true) - $startedAt, 1_000_000));

        $payload = $collection->toArray();
        $payload['selected'] = array_map(
            static fn (OptionItem $item): array => $item->toArray(),
            $resolvedSelected,
        );

        $versionOrBodyHash = $provider instanceof CacheableOptionProvider
            ? ($provider->etag($query) ?? hash('sha256', SelectedHydrator::canonicalJson($payload)))
            : hash('sha256', SelectedHydrator::canonicalJson($payload));

        $etag = SelectedHydrator::computeEtag(
            provider: $provider,
            query: $query,
            versionOrBodyHash: $versionOrBodyHash,
            locale: $locale,
            tenantId: $context->tenantId,
            visibility: $visibility,
            userId: $normalizedUserId,
        );

        $this->dispatchResolved($context->formId, $normalizedField, $provider::class, $durationMs, count($collection->items), 'miss');

        if (SelectedHydrator::etagMatches($ifNoneMatch, $etag)) {
            return new JsonResponse(
                ['notModified' => true, 'etag' => $etag],
                200,
                [
                    HeadlessSchemaFormat::HEADER => (string) $schemaFormat,
                    'ETag' => $etag,
                    'Cache-Control' => 'private, no-cache',
                ],
            );
        }

        $payload['etag'] = $etag;

        return new JsonResponse(
            $payload,
            200,
            [
                HeadlessSchemaFormat::HEADER => (string) $schemaFormat,
                'ETag' => $etag,
                'Cache-Control' => 'private, no-cache',
            ],
        );
    }

    /**
     * @param  'hit'|'miss'|'not_modified'  $cacheOutcome
     */
    private function dispatchResolved(
        string $formKey,
        string $field,
        string $providerClass,
        int $durationMs,
        int $resultCount,
        string $cacheOutcome,
    ): void {
        if (! $this->container->bound('events')) {
            return;
        }

        $events = $this->container->make('events');
        if ($events instanceof EventDispatcher) {
            $events->dispatch(new OptionsResolved(
                formKey: $formKey,
                field: SpanAttributeSanitizer::normalizeFieldPath($field),
                providerId: SelectedHydrator::providerId($providerClass),
                providerClass: $providerClass,
                operation: 'search',
                durationMs: $durationMs,
                resultCount: $resultCount,
                cacheOutcome: $cacheOutcome,
                error: false,
            ));
        }
    }
}
