<?php

declare(strict_types=1);

namespace Eidos\Forms\Mcp;

use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\FeatureFlagGate;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use ReflectionClass;
use Throwable;

/**
 * @phpstan-type EffectiveSchema array{
 *     rawNodes: list<NodeContract>,
 *     nodes: list<NodeContract>,
 *     config: FormConfig,
 *     version: int,
 *     driverFingerprint: string,
 *     prunedPaths: list<string>,
 *     featureGate: FeatureFlagGate|null,
 *     featureScope: mixed,
 * }
 */
final class McpToolRegistry
{
    public function __construct(
        private readonly FormBuilderRegistry $registry,
        private readonly SchemaSerializer $serializer,
    ) {}

    /**
     * List registered forms that explicitly opt in via `exposeToMcp(true)`.
     *
     * @param  array<string, mixed>  $authContext
     * @return list<array{
     *     formKey: string,
     *     form: AbstractForm,
     *     config: FormConfig,
     *     version: int,
     *     effective: EffectiveSchema|null,
     * }>
     */
    public function exposedForms(?Request $request = null, array $authContext = []): array
    {
        $resolvedRequest = $request ?? (($authContext['request'] ?? null) instanceof Request ? $authContext['request'] : null);
        $all = $this->registry->all();
        ksort($all);

        $exposed = [];
        foreach (array_keys($all) as $formKey) {
            $entry = $this->resolveExposedForm($formKey, $resolvedRequest, $authContext);
            if ($entry !== null) {
                $exposed[] = $entry;
            }
        }

        return $exposed;
    }

    /**
     * Resolve a single registered form only when it explicitly opts in via `exposeToMcp(true)`.
     *
     * @param  array<string, mixed>  $authContext
     * @return array{
     *     formKey: string,
     *     form: AbstractForm,
     *     config: FormConfig,
     *     version: int,
     *     effective: EffectiveSchema|null,
     * }|null
     */
    public function resolveExposedForm(string $formKey, ?Request $request = null, array $authContext = []): ?array
    {
        if (! $this->registry->hasForm($formKey)) {
            return null;
        }

        try {
            $form = $this->registry->resolve($formKey);
            $config = $form->getConfig();
            $version = $form->version();

            if (! $config->isExposedToMcp()) {
                return null;
            }

            $effective = null;
            if ($request !== null) {
                $effective = $this->serializer->resolveEffectiveSchema($form, $request, [
                    'user' => $request->user(),
                    'record' => $form->getRecord(),
                    'form' => $form,
                    'request' => $request,
                    ...$authContext,
                ]);
                $config = $effective['config'];
                $version = $effective['version'];

                if (! $config->isExposedToMcp()) {
                    return null;
                }
            }
        } catch (Throwable) {
            return null;
        }

        return [
            'formKey' => $formKey,
            'form' => $form,
            'config' => $config,
            'version' => $version,
            'effective' => $effective,
        ];
    }

    public function resolveFormTitle(AbstractForm $form, string $formKey): string
    {
        $reflection = new ReflectionClass($form);
        if (! $reflection->isAnonymous()) {
            return $reflection->getShortName();
        }

        $normalized = str_replace(['-', '_', '.'], ' ', $formKey);
        $studly = Str::studly($normalized);

        return $studly !== '' ? $studly : 'Form';
    }
}
