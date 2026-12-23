<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Headless;

use Eidos\Forms\Events\Observability\ValidationFailed;
use Eidos\Forms\Headless\HeadlessErrorResponse;
use Eidos\Forms\Headless\HeadlessRequestGuard;
use Eidos\Forms\Headless\HeadlessSchemaFormat;
use Eidos\Forms\Observability\SpanAttributeSanitizer;
use Eidos\Forms\Support\FormBuilderContext;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PrecognitionResponse;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final class HeadlessValidateController
{
    public function __construct(
        private readonly HeadlessRequestGuard $guard,
        private readonly Container $container,
    ) {}

    public function __invoke(Request $request, string $formKey): Response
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

        $form = $prepared['form'];
        $schemaFormat = $prepared['schemaFormat'];
        $decoded = $this->guard->decodeJsonObject($request, $schemaFormat);

        if ($decoded instanceof JsonResponse) {
            return $decoded;
        }

        $values = $decoded['values'] ?? $decoded;
        if (! is_array($values)) {
            return HeadlessErrorResponse::make(
                FormErrorCode::InvalidPayload,
                'The values field must be a JSON object.',
                422,
                schemaFormat: $schemaFormat,
            );
        }

        /** @var list<string>|null $only */
        $only = null;
        if (array_key_exists('only', $decoded) && $decoded['only'] !== null) {
            if (! is_array($decoded['only']) || ! array_is_list($decoded['only'])) {
                return HeadlessErrorResponse::make(
                    FormErrorCode::InvalidPayload,
                    'The only field must be a list of field paths.',
                    422,
                    schemaFormat: $schemaFormat,
                );
            }

            $only = [];
            foreach ($decoded['only'] as $path) {
                if (is_string($path) && $path !== '') {
                    $only[] = $path;
                }
            }
        }

        $acknowledged = [];
        if (isset($decoded['acknowledgedWarnings']) && is_array($decoded['acknowledgedWarnings'])) {
            foreach ($decoded['acknowledgedWarnings'] as $warning) {
                if (is_string($warning) && $warning !== '') {
                    $acknowledged[] = $warning;
                }
            }
        }

        $validationInput = $this->normalizeAssoc($values);
        if ($acknowledged !== []) {
            $validationInput['acknowledged_warnings'] = $acknowledged;
        }

        $subRequest = Request::create(
            uri: $request->getRequestUri(),
            method: 'POST',
            parameters: $validationInput,
            cookies: $request->cookies->all(),
            files: [],
            server: $request->server->all(),
            content: json_encode($validationInput, JSON_THROW_ON_ERROR),
        );
        $subRequest->headers->replace($request->headers->all());
        $subRequest->headers->set('Accept', 'application/json');
        $subRequest->headers->set('Content-Type', 'application/json');
        $subRequest->attributes->replace($request->attributes->all());
        $subRequest->setUserResolver($request->getUserResolver());
        if ($request->hasSession()) {
            $subRequest->setLaravelSession($request->session());
        }

        $result = $form->validateRequest($subRequest, onlyKeys: $only, isSubmit: false);
        $isPrecognitive = $request->isPrecognitive();

        if (! $result['valid']) {
            $this->dispatchValidationFailed(
                formKey: $form->id(),
                version: $form->version(),
                precognitive: $isPrecognitive,
                errors: $result['errors'],
            );
        }

        if ($isPrecognitive) {
            $response = PrecognitionResponse::make($request, $result, formId: $form->id());
            $response->headers->set(HeadlessSchemaFormat::HEADER, (string) $schemaFormat);

            return $response;
        }

        $actionable = $result['actionableErrors'] ?? [];
        /** @var array<string, list<array<string, mixed>>> $normalizedErrors */
        $normalizedErrors = [];
        foreach ($result['errors'] as $path => $messages) {
            if (isset($actionable[$path]) && $actionable[$path] !== []) {
                $normalizedErrors[$path] = $actionable[$path];

                continue;
            }

            $normalizedErrors[$path] = array_map(
                static fn (string $message): array => ['message' => $message, 'action' => null],
                $messages,
            );
        }

        $warnings = $result['warnings'] ?? [];
        $positive = $result['positive'] ?? [];
        $info = $result['info'] ?? [];

        return new JsonResponse(
            [
                'valid' => $result['valid'],
                'errors' => $normalizedErrors === [] ? new stdClass : $normalizedErrors,
                'warnings' => $warnings === [] ? new stdClass : $warnings,
                'positive' => $positive === [] ? new stdClass : $positive,
                'info' => $info === [] ? new stdClass : $info,
            ],
            200,
            [
                HeadlessSchemaFormat::HEADER => (string) $schemaFormat,
                'Cache-Control' => 'no-store',
            ],
        );
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function dispatchValidationFailed(string $formKey, int $version, bool $precognitive, array $errors): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        /** @var array<string, list<string>> $failures */
        $failures = [];
        foreach (array_keys($errors) as $path) {
            $normalizedPath = SpanAttributeSanitizer::normalizeFieldPath($path);
            if ($normalizedPath !== '') {
                $failures[$normalizedPath] = ['invalid'];
            }
        }

        $events = $this->container->make('events');
        if ($events instanceof EventDispatcher) {
            $events->dispatch(new ValidationFailed(
                formKey: $formKey,
                version: $version,
                transport: FormBuilderContext::TRANSPORT_HEADLESS,
                precognitive: $precognitive,
                failures: $failures,
            ));
        }
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizeAssoc(array $input): array
    {
        /** @var array<string, mixed> $out */
        $out = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
