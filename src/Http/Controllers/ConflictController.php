<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Eidos\Forms\Conflicts\BaseSource;
use Eidos\Forms\Conflicts\ConflictResolver;
use Eidos\Forms\Events\Ux\OptimisticLockConflicted;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Persistence\OptimisticLockGuard;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\Response;

final class ConflictController
{
    public const string ACTOR_RESOLVER_BINDING = 'form-builder.conflict-actor-resolver';

    public function __construct(
        private readonly Container $container,
        private readonly ConflictResolver $resolver,
        private readonly ValidatorFactory $validatorFactory,
    ) {}

    public function __invoke(Request $request, string $formKey): JsonResponse
    {
        return $this->diff($request, $formKey);
    }

    public function diff(Request $request, string $formKey): JsonResponse
    {
        $resolved = $this->resolveContextAndForm($request, $formKey);
        if ($resolved === null) {
            return $this->errorResponse(
                FormErrorCode::InvalidContextToken,
                'The form context token is invalid or has expired.',
                Response::HTTP_FORBIDDEN,
            );
        }

        [$context, $form] = $resolved;

        if ($context->purpose === 'preview') {
            return $this->errorResponse(
                FormErrorCode::PreviewTokenReadOnly,
                'Preview tokens are read-only and cannot resolve conflicts.',
                Response::HTTP_FORBIDDEN,
            );
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'mine' => ['required', 'array'],
            'base' => ['sometimes', 'nullable', 'array'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'code' => FormErrorCode::InvalidPayload->value,
                'details' => [
                    'errors' => $validator->errors()->toArray(),
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, ['Cache-Control' => 'no-store']);
        }

        if (
            $context->subjectType === null
            || $context->subjectId === null
            || ! class_exists($context->subjectType)
            || ! is_subclass_of($context->subjectType, Model::class)
        ) {
            return $this->errorResponse(
                FormErrorCode::SubjectDeleted,
                'The target record is no longer available.',
                Response::HTTP_GONE,
            );
        }

        /** @var class-string<Model> $subjectClass */
        $subjectClass = $context->subjectType;
        $fresh = $subjectClass::query()->find($context->subjectId);
        if (! $fresh instanceof Model || (method_exists($fresh, 'trashed') && $fresh->trashed() === true)) {
            return $this->errorResponse(
                FormErrorCode::SubjectDeleted,
                'This record was deleted by another user.',
                Response::HTTP_GONE,
            );
        }

        $actualLockHash = OptimisticLockGuard::computeHash($fresh);
        if ($context->optimisticLockHash !== null && hash_equals($context->optimisticLockHash, $actualLockHash)) {
            return $this->errorResponse(
                FormErrorCode::NoConflict,
                'No conflict detected; resubmit your changes.',
                Response::HTTP_CONFLICT,
            );
        }

        /** @var array<string, mixed> $mine */
        $mine = is_array($request->input('mine')) ? $request->input('mine') : [];
        /** @var array<string, mixed> $clientBase */
        $clientBase = is_array($request->input('base')) ? $request->input('base') : [];

        $baseStrategy = $this->resolveBaseSource();
        $resolvedBase = $this->resolver->resolveBase($form, $fresh, $context->optimisticLockHash, $clientBase, $baseStrategy);

        $fields = $this->resolver->diffDetailed($form, $fresh, $mine, $resolvedBase['base'], [
            'user' => $request->user(),
            'request' => $request,
        ]);

        $resolutionTtl = $this->readPositiveIntConfig('form-builder.conflicts.resolution_token_ttl_minutes', 15);
        $resolutionToken = $this->resolver->issueResolutionToken($context, $fresh, $request, $resolutionTtl);

        $rawUpdatedAt = $fresh->getAttribute('updated_at');
        $updatedAt = $rawUpdatedAt instanceof DateTimeInterface
            ? CarbonImmutable::instance($rawUpdatedAt)->setTimezone('UTC')->toIso8601ZuluString()
            : CarbonImmutable::now('UTC')->toIso8601ZuluString();

        $updatedBy = $this->resolveActor($fresh);

        if ($this->container->bound('events')) {
            Event::dispatch(new OptimisticLockConflicted(
                formKey: $formKey,
                subjectType: $context->subjectType,
                subjectId: $context->subjectId,
                tenantId: $context->tenantId,
            ));
        }

        return new JsonResponse([
            'conflict' => [
                'theirs' => [
                    'updatedAt' => $updatedAt,
                    'updatedBy' => $updatedBy,
                ],
                'baseSource' => $resolvedBase['source'],
                'fields' => $fields,
                'resolutionToken' => $resolutionToken,
            ],
        ], Response::HTTP_OK, [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array{id: int|string, name: string}|null
     */
    private function resolveActor(Model $fresh): ?array
    {
        if (! $this->container->bound(self::ACTOR_RESOLVER_BINDING)) {
            return null;
        }

        $resolver = $this->container->make(self::ACTOR_RESOLVER_BINDING);
        if (! $resolver instanceof Closure) {
            return null;
        }

        $actor = $resolver($fresh);
        if (! is_array($actor)) {
            return null;
        }

        $id = $actor['id'] ?? null;
        $name = $actor['name'] ?? null;
        if ((! is_int($id) && ! is_string($id)) || ! is_string($name) || trim($name) === '') {
            return null;
        }

        return [
            'id' => $id,
            'name' => trim($name),
        ];
    }

    private function resolveBaseSource(): BaseSource
    {
        if (! $this->container->bound('config')) {
            return BaseSource::RevisionThenClient;
        }

        $raw = $this->container->make('config')->get('form-builder.conflicts.base_source', 'revision_then_client');

        return is_string($raw)
            ? (BaseSource::tryFrom(strtolower(trim($raw))) ?? BaseSource::RevisionThenClient)
            : BaseSource::RevisionThenClient;
    }

    private function readPositiveIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_int($value) && $value > 0
            ? $value
            : (is_numeric($value) && (int) $value > 0 ? (int) $value : $default);
    }

    /**
     * @return array{0: ContextTokenPayload, 1: AbstractForm}|null
     */
    private function resolveContextAndForm(Request $request, string $formKey): ?array
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload || ! hash_equals($context->formId, $formKey)) {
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

        return [$context, $form];
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'message' => $message,
            'code' => $code->value,
        ], $status, [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
