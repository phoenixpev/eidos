<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Side-effect-free HTTP endpoint serving deferred lazy node subtrees.
 *
 * Unknown and `canSee`-pruned nodes return the exact same `404 node_not_found` response
 * so existence of unauthorized sections is never leaked.
 */
final class LazyNodeController
{
    public function __construct(
        private readonly Container $container,
        private readonly SchemaSerializer $serializer,
    ) {}

    public function __invoke(Request $request, string $formKey, string $nodeKey): JsonResponse
    {
        return $this->show($request, $formKey, $nodeKey);
    }

    public function show(Request $request, string $formKey, string $nodeKey): JsonResponse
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

        if ($nodeKey === '' || preg_match('/\A[A-Za-z0-9_.-]{1,255}\z/', $nodeKey) !== 1) {
            return $this->nodeNotFoundResponse();
        }

        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $effective = $this->serializer->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $context->tenantId,
            resolveTenant: false,
        );

        $targetNode = $this->findNodeByKey($effective['nodes'], $nodeKey, $authContext, null);
        if (! $targetNode instanceof NodeContract) {
            return $this->nodeNotFoundResponse();
        }

        return new JsonResponse([
            'node' => $targetNode->toArray($authContext),
        ], Response::HTTP_OK, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Match deterministic `nodeKey` (dot path with `.` replaced by `__`).
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     */
    private function findNodeByKey(
        array $nodes,
        string $targetKey,
        array $authContext,
        ?string $prefix,
    ): ?NodeContract {
        foreach ($nodes as $node) {
            if (! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext)) {
                continue;
            }

            $name = $node->getName();
            $path = $prefix !== null && $prefix !== ''
                ? CapabilityAllowlistCollector::joinPath($prefix, $name)
                : $name;
            $candidateKey = str_replace('.', '__', $path);

            if ($path !== '' && hash_equals($targetKey, $candidateKey)) {
                return $node;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $path;

                $found = $this->findNodeByKey($node->getChildren(), $targetKey, $authContext, $nextPrefix);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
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

    private function nodeNotFoundResponse(): JsonResponse
    {
        return $this->errorResponse(
            FormErrorCode::NodeNotFound,
            'The requested node could not be found.',
            Response::HTTP_NOT_FOUND,
        );
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'message' => $message,
            'code' => $code->value,
        ], $status, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
