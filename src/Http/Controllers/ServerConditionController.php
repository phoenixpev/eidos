<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Engine\Values;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Logic\ContextVariable;
use Eidos\Forms\Logic\ContextVariableResolver;
use Eidos\Forms\Logic\ServerConditionDefinition;
use Eidos\Forms\Logic\ServerConditionEvaluator;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final class ServerConditionController
{
    public const string SERVER_TIME_HEADER = 'X-Form-Server-Time';

    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly SchemaSerializer $serializer,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
    ) {}

    public function __invoke(Request $request, string $formKey): JsonResponse
    {
        return $this->evaluate($request, $formKey);
    }

    public function evaluate(Request $request, string $formKey): JsonResponse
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

        $validator = $this->validatorFactory->make($request->all(), [
            'requests' => ['nullable', 'array'],
            'requests.*.key' => ['required_with:requests', 'string', 'max:255'],
            'requests.*.scope' => ['nullable', 'string', 'max:255'],
            'keys' => ['nullable', 'array'],
            'keys.*' => ['string', 'max:512'],
            'values' => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $entries = $this->parseRequestedEntries($request);
        if ($entries === null) {
            return $this->validationFailedResponse([
                'keys' => ['At least one condition key is required.'],
            ]);
        }

        $maxKeys = $this->readPositiveIntConfig('form-builder.logic.server_conditions.max_keys_per_request', 50);
        if (count($entries) > $maxKeys) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => "A maximum of {$maxKeys} condition keys may be evaluated per request.",
                'details' => [
                    'max_keys_per_request' => $maxKeys,
                    'requested' => count($entries),
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, $this->responseHeaders());
        }

        $user = $request->user();
        $viewer = $user instanceof Authenticatable ? $user : null;

        $authContext = [
            'user' => $viewer,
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

        $visiblePaths = [];
        $allDefinitions = $this->collectDefinitions($effective['config'], $effective['nodes'], $authContext, true, null, $visiblePaths);

        // Authorize every entry before evaluating anything; unknown and forbidden are indistinguishable 403.
        $authorized = [];
        foreach ($entries as $entry) {
            $key = $entry['key'];
            $scope = $entry['scope'];

            if ($scope !== null && ! $this->isValidScopePath($scope)) {
                return $this->forbiddenConditionResponse();
            }

            $definition = $allDefinitions[$key] ?? null;
            if (! $definition instanceof ServerConditionDefinition) {
                return $this->forbiddenConditionResponse();
            }

            if ($definition->targetPath !== null && ! $this->isTargetVisible($definition->targetPath, $visiblePaths)) {
                return $this->forbiddenConditionResponse();
            }

            $authorized[] = [
                'flagKey' => $scope !== null ? "{$key}@{$scope}" : $key,
                'definition' => $definition,
                'scope' => $scope,
            ];
        }

        $variables = $this->resolveVariables($formKey, $effective['config'], $context, $request, $viewer);
        $clientValues = $this->extractClientValues($request->input('values'));
        $subject = $this->resolveSubject($form, $context);
        $guestKey = $viewer === null ? $context->ownerKey : null;

        $evaluator = $this->container->make(ServerConditionEvaluator::class);
        $flags = [];
        foreach ($authorized as $item) {
            $definition = $item['definition'];
            $scope = $item['scope'];
            $declaredValues = $this->extractDeclaredValues($definition, $clientValues, $variables['values'], $scope);
            $scopeRow = $scope !== null ? $this->extractScopeRow($definition, $clientValues, $scope) : null;

            $flags[$item['flagKey']] = $evaluator->evaluate(
                formKey: $formKey,
                definition: $definition,
                declaredValues: $declaredValues,
                scope: $scope,
                scopeRow: $scopeRow,
                user: $viewer,
                tenantId: $context->tenantId,
                subject: $subject,
                variables: $variables['values'],
                guestKey: $guestKey,
            );
        }

        $response = [
            'flags' => $flags === [] ? new stdClass : $flags,
            'meta' => [
                'variables' => $variables['perRequestMeta'] === [] ? new stdClass : $variables['perRequestMeta'],
            ],
        ];

        return new JsonResponse($response, Response::HTTP_OK, $this->responseHeaders());
    }

    /**
     * @return list<array{key: string, scope: string|null}>|null
     */
    private function parseRequestedEntries(Request $request): ?array
    {
        $rawRequests = $request->input('requests');
        if (is_array($rawRequests) && $rawRequests !== []) {
            $entries = [];
            foreach ($rawRequests as $entry) {
                if (! is_array($entry) || ! isset($entry['key']) || ! is_string($entry['key']) || trim($entry['key']) === '') {
                    return null;
                }

                $rawScope = $entry['scope'] ?? null;
                $scope = is_string($rawScope) && trim($rawScope) !== '' ? trim($rawScope) : null;
                $entries[] = [
                    'key' => trim($entry['key']),
                    'scope' => $scope,
                ];
            }

            return $entries;
        }

        $rawKeys = $request->input('keys');
        if (is_array($rawKeys) && $rawKeys !== []) {
            $entries = [];
            foreach ($rawKeys as $entry) {
                if (! is_string($entry) || trim($entry) === '') {
                    return null;
                }

                $trimmed = trim($entry);
                if (str_contains($trimmed, '@')) {
                    [$key, $scope] = explode('@', $trimmed, 2);
                    if ($key === '' || $scope === '') {
                        return null;
                    }
                    $entries[] = ['key' => $key, 'scope' => $scope];
                } else {
                    $entries[] = ['key' => $trimmed, 'scope' => null];
                }
            }

            return $entries;
        }

        return null;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, true>  $visiblePaths
     * @return array<string, ServerConditionDefinition>
     */
    private function collectDefinitions(
        object $config,
        array $nodes,
        array $authContext,
        bool $ancestorCanSee,
        ?string $prefix,
        array &$visiblePaths,
    ): array {
        $definitions = [];

        if (method_exists($config, 'getServerConditions')) {
            $configDefs = $config->getServerConditions();
            if (is_array($configDefs)) {
                foreach ($configDefs as $key => $def) {
                    if ($def instanceof ServerConditionDefinition) {
                        $definitions[is_string($key) && $key !== '' ? $key : $def->key] = $def;
                    }
                }
            }
        }

        $this->walkNodes($nodes, $authContext, $ancestorCanSee, $prefix, $visiblePaths, $definitions);

        return $definitions;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, true>  $visiblePaths
     * @param  array<string, ServerConditionDefinition>  $definitions
     */
    private function walkNodes(
        array $nodes,
        array $authContext,
        bool $ancestorCanSee,
        ?string $prefix,
        array &$visiblePaths,
        array &$definitions,
    ): void {
        foreach ($nodes as $node) {
            $canSee = $ancestorCanSee && CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);

            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($canSee) {
                    $visiblePaths[$containerPath] = true;
                    $this->extractNodeServerConditions($node, $definitions);
                }

                foreach ($node->getBlocks() as $block) {
                    $this->walkNodes(
                        $block->getSchema(),
                        $authContext,
                        $canSee && $block->canBeSeen($authContext),
                        "{$containerPath}.{$block->getType()}.{$node->getDataKey()}",
                        $visiblePaths,
                        $definitions,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($canSee) {
                    $visiblePaths[$containerPath] = true;
                    $this->extractNodeServerConditions($node, $definitions);
                }

                $this->walkNodes(
                    [...$node->getChildren(), ...$node->getPivotSchema()],
                    $authContext,
                    $canSee,
                    $containerPath,
                    $visiblePaths,
                    $definitions,
                );

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;
                if ($canSee && $nextPrefix !== null && $nextPrefix !== '') {
                    $visiblePaths[$nextPrefix] = true;
                }
                if ($canSee) {
                    $this->extractNodeServerConditions($node, $definitions);
                }

                $this->walkNodes($node->getChildren(), $authContext, $canSee, $nextPrefix, $visiblePaths, $definitions);

                continue;
            }

            if ($node instanceof FieldContract || $node instanceof AbstractDisplayElement) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($canSee) {
                    $visiblePaths[$path] = true;
                    $this->extractNodeServerConditions($node, $definitions);
                }
            }
        }
    }

    /**
     * @param  array<string, ServerConditionDefinition>  $definitions
     */
    private function extractNodeServerConditions(object $node, array &$definitions): void
    {
        if (! method_exists($node, 'getServerConditions')) {
            return;
        }

        $nodeDefs = $node->getServerConditions();
        if (! is_array($nodeDefs)) {
            return;
        }

        foreach ($nodeDefs as $def) {
            if ($def instanceof ServerConditionDefinition) {
                $definitions[$def->key] = $def;
            }
        }
    }

    /**
     * @param  array<string, true>  $visiblePaths
     */
    private function isTargetVisible(string $targetPath, array $visiblePaths): bool
    {
        if (isset($visiblePaths[$targetPath])) {
            return true;
        }

        $normalized = preg_replace('/\.\d+(?=\.)/', '', $targetPath) ?? $targetPath;
        if (isset($visiblePaths[$normalized])) {
            return true;
        }

        $withoutWildcards = str_replace('.*.', '.', $targetPath);

        return isset($visiblePaths[$withoutWildcards]);
    }

    /**
     * @return array{values: array{context: array<string, mixed>, user: array<string, mixed>}, perRequestMeta: array<string, mixed>}
     */
    private function resolveVariables(
        string $formKey,
        object $config,
        ContextTokenPayload $context,
        Request $request,
        ?Authenticatable $viewer,
    ): array {
        $frozenContext = $this->extractClientValues($context->vars['context'] ?? null);
        $frozenUser = $this->extractClientValues($context->vars['user'] ?? null);
        if (! array_key_exists('authenticated', $frozenUser)) {
            $frozenUser['authenticated'] = $viewer !== null;
        }

        /** @var array<string, ContextVariable|Closure|string|int|float|bool|array<int|string, mixed>|null> $contextDefs */
        $contextDefs = [];
        if (method_exists($config, 'getContextVariables')) {
            $rawDefs = $config->getContextVariables();
            if (is_array($rawDefs)) {
                foreach ($rawDefs as $key => $def) {
                    if (
                        is_string($key)
                        && $key !== ''
                        && (
                            $def instanceof ContextVariable
                            || $def instanceof Closure
                            || $def === null
                            || is_scalar($def)
                            || is_array($def)
                        )
                    ) {
                        $contextDefs[$key] = $def;
                    }
                }
            }
        }

        if ($contextDefs === []) {
            return [
                'values' => [
                    'context' => $frozenContext,
                    'user' => $frozenUser,
                ],
                'perRequestMeta' => [],
            ];
        }

        $perRequest = $this->container->make(ContextVariableResolver::class)->resolvePerRequest(
            formKey: $formKey,
            contextDefinitions: $contextDefs,
            frozenContext: $frozenContext,
            request: $request,
            user: $viewer,
        );

        $perRequestOnly = [];
        foreach ($contextDefs as $key => $def) {
            if ($def instanceof ContextVariable && $def->isPerRequest()) {
                $perRequestOnly[$key] = $perRequest['context'][$key] ?? null;
            }
        }

        return [
            'values' => [
                'context' => $perRequest['context'],
                'user' => $frozenUser,
            ],
            'perRequestMeta' => $perRequestOnly !== [] ? ['context' => $perRequestOnly] : [],
        ];
    }

    /**
     * Strictly extract ONLY each definition's declared `dependsOn` values; ignore everything else.
     *
     * @param  array<string, mixed>  $clientValues
     * @param  array{context: array<string, mixed>, user: array<string, mixed>}  $variables
     * @return array<string, mixed>
     */
    private function extractDeclaredValues(
        ServerConditionDefinition $definition,
        array $clientValues,
        array $variables,
        ?string $scope,
    ): array {
        $declared = [];

        foreach ($definition->dependsOn as $dep) {
            if (str_starts_with($dep, '$context.')) {
                $declared[$dep] = PathResolver::get($variables['context'], substr($dep, 9));

                continue;
            }

            if (str_starts_with($dep, '$user.')) {
                $declared[$dep] = PathResolver::get($variables['user'], substr($dep, 6));

                continue;
            }

            if (str_starts_with($dep, '$.') && $scope !== null) {
                $relPath = substr($dep, 2);
                $scopedBucket = $clientValues[$scope] ?? null;
                $raw = is_array($scopedBucket)
                    ? PathResolver::get($scopedBucket, $relPath)
                    : PathResolver::get($clientValues, "{$scope}.{$relPath}");
                $declared[$dep] = Values::normalize($raw);

                continue;
            }

            $declared[$dep] = Values::normalize(PathResolver::get($clientValues, $dep));
        }

        return $declared;
    }

    /**
     * @param  array<string, mixed>  $clientValues
     * @return array<string, mixed>|null
     */
    private function extractScopeRow(
        ServerConditionDefinition $definition,
        array $clientValues,
        string $scope,
    ): ?array {
        $row = [];

        foreach ($definition->dependsOn as $dep) {
            if (! str_starts_with($dep, '$.')) {
                continue;
            }

            $relPath = substr($dep, 2);
            $scopedBucket = $clientValues[$scope] ?? null;
            $raw = is_array($scopedBucket)
                ? PathResolver::get($scopedBucket, $relPath)
                : PathResolver::get($clientValues, "{$scope}.{$relPath}");
            $row[$relPath] = Values::normalize($raw);
        }

        return $row !== [] ? $row : null;
    }

    private function resolveSubject(AbstractForm $form, ContextTokenPayload $context): ?Model
    {
        $record = $form->getRecord();
        if ($record !== null) {
            return $record;
        }

        if ($context->submissionId !== null && $context->submissionId !== '') {
            $submission = FormSubmission::query()
                ->forTenant($context->tenantId)
                ->whereKey($context->submissionId)
                ->first();

            return $submission instanceof FormSubmission ? $submission : null;
        }

        return null;
    }

    private function isValidScopePath(string $scope): bool
    {
        return $scope !== ''
            && ! str_contains($scope, '..')
            && ! str_contains($scope, "\0")
            && preg_match('/\A[A-Za-z0-9_.\-]+\z/', $scope) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractClientValues(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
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

    /**
     * @return array<string, string>
     */
    private function responseHeaders(): array
    {
        return [
            ...self::SECURITY_HEADERS,
            self::SERVER_TIME_HEADER => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }

    private function forbiddenConditionResponse(): JsonResponse
    {
        // Identical response for unknown keys and canSee-forbidden keys to prevent existence oracles.
        return $this->errorResponse(
            FormErrorCode::Forbidden,
            'You are not allowed to evaluate one or more requested conditions.',
            Response::HTTP_FORBIDDEN,
        );
    }

    /**
     * @param  array<int|string, array<int, string>>  $errors
     */
    private function validationFailedResponse(array $errors): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::ValidationFailed->value,
            'code' => FormErrorCode::ValidationFailed->value,
            'message' => 'The given data was invalid.',
            'details' => [
                'errors' => $errors,
            ],
        ], Response::HTTP_UNPROCESSABLE_ENTITY, $this->responseHeaders());
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'error' => $code->value,
            'code' => $code->value,
            'message' => $message,
        ], $status, $this->responseHeaders());
    }

    private function readPositiveIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_int($value) && $value >= 1
            ? $value
            : (is_numeric($value) && (int) $value >= 1 ? (int) $value : $default);
    }
}
