<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers\Headless;

use Eidos\Forms\Contracts\HeadlessFormRegistryContract;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Headless\HeadlessConfig;
use Eidos\Forms\Headless\HeadlessErrorResponse;
use Eidos\Forms\Headless\HeadlessRequestGuard;
use Eidos\Forms\Headless\HeadlessSchemaFormat;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HeadlessFormsController
{
    public function __construct(
        private readonly HeadlessFormRegistryContract $registry,
        private readonly HeadlessRequestGuard $guard,
        private readonly Container $container,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $config = $this->guard->resolveConfig();
        if (
            $config === null
            || $config->get('form-builder.headless.enabled', false) !== true
            || $config->get('form-builder.headless.discovery_endpoint', false) !== true
        ) {
            return HeadlessErrorResponse::make(
                FormErrorCode::FormNotFound,
                'Form discovery is disabled.',
                404,
            );
        }

        $schemaFormat = HeadlessSchemaFormat::negotiate($request, $config);
        if ($schemaFormat === null) {
            return HeadlessErrorResponse::make(
                FormErrorCode::UnsupportedSchemaFormat,
                'The requested schema format version is not supported.',
                406,
                ['supported' => HeadlessSchemaFormat::supportedFormats($config)],
            );
        }

        /** @var array<string, Authenticatable|null> $usersByGuard */
        $usersByGuard = [];
        $hasAnyAuthenticatedUser = false;
        $hasAnyNonGuest = false;
        $items = [];

        foreach ($this->registry->all() as $formKey => $formClass) {
            $form = $this->container->make($formClass);
            if (! $form instanceof AbstractForm) {
                continue;
            }

            $headlessConfig = HeadlessConfig::fromForm($form, $config);
            if (! array_key_exists($headlessConfig->guard, $usersByGuard)) {
                $usersByGuard[$headlessConfig->guard] = $this->guard->resolveAuthenticatedUser($request, $headlessConfig->guard);
            }
            $user = $usersByGuard[$headlessConfig->guard];
            if ($user instanceof Authenticatable) {
                $hasAnyAuthenticatedUser = true;
            }

            if (! $headlessConfig->guest) {
                $hasAnyNonGuest = true;
                if (! $user instanceof Authenticatable) {
                    continue;
                }

                if (! $this->guard->userHasAllAbilities($user, $headlessConfig->abilities)) {
                    continue;
                }
            }

            if (method_exists($form, 'canSee') && $form->canSee(['user' => $user, 'request' => $request, 'form' => $form]) === false) {
                continue;
            }

            $label = method_exists($form, 'label') && is_string($form->label())
                ? $form->label()
                : $formKey;

            $items[] = [
                'formKey' => $formKey,
                'version' => $form->version(),
                'label' => $label,
            ];
        }

        if ($items === [] && $hasAnyNonGuest && ! $hasAnyAuthenticatedUser) {
            return HeadlessErrorResponse::make(
                FormErrorCode::Unauthenticated,
                'Authentication is required.',
                401,
                schemaFormat: $schemaFormat,
            );
        }

        return new JsonResponse(
            ['data' => $items],
            200,
            [
                HeadlessSchemaFormat::HEADER => (string) $schemaFormat,
                'Cache-Control' => 'no-store',
            ],
        );
    }
}
