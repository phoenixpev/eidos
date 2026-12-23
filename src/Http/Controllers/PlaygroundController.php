<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Enums\Density;
use Eidos\Forms\Enums\ThemePreset;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\DateTimePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\HiddenInput;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\SegmentedControl;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TagInput;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\TimePicker;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\DevToolsGate;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Testing\FakeDataGenerator;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use ReflectionClass;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class PlaygroundController
{
    /** @var list<string> */
    private const array VISUAL_STATES = [
        'default',
        'filled',
        'disabled',
        'readonly',
        'loading',
        'warning',
        'error',
    ];

    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store, private',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(
        private readonly Container $container,
        private readonly FormBuilderRegistry $registry,
        private readonly FakeDataGenerator $fakeDataGenerator,
        private readonly ValidatorFactory $validatorFactory,
    ) {}

    public function __invoke(Request $request): Response
    {
        if (! DevToolsGate::isPlaygroundEnabled($this->container)) {
            abort(404);
        }

        $payload = $this->buildPayload($request);

        if (($request->expectsJson() || $request->query('format') === 'json' || $request->route('format') === 'json') && ! $request->header('X-Inertia')) {
            return new JsonResponse($payload, 200, self::SECURITY_HEADERS);
        }

        $inertiaComponent = $this->playgroundInertiaComponent();
        if ($inertiaComponent !== null && class_exists(Inertia::class)) {
            $response = Inertia::render($inertiaComponent, [
                'playground' => $payload,
            ])->toResponse($request);

            foreach (self::SECURITY_HEADERS as $header => $value) {
                $response->headers->set($header, $value);
            }

            return $response;
        }

        return new HttpResponse(
            $this->renderHtmlSummary($payload),
            200,
            [
                ...self::SECURITY_HEADERS,
                'Content-Type' => 'text/html; charset=UTF-8',
            ],
        );
    }

    public function fakeData(Request $request, string $formKey): JsonResponse
    {
        if (! DevToolsGate::isInspectorEnabled($this->container)) {
            abort(404);
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'seed' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors()->toArray(),
            ], 422, self::SECURITY_HEADERS);
        }

        if (! $this->registry->hasForm($formKey)) {
            abort(404);
        }

        $validated = $validator->validated();
        $seed = isset($validated['seed']) && is_numeric($validated['seed'])
            ? (int) $validated['seed']
            : random_int(1, 2147483647);

        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if (! $form instanceof AbstractForm) {
            $form = $this->registry->resolve($formKey);
        }
        $values = $this->fakeDataGenerator->generate(
            form: $form,
            seed: $seed,
            overrides: [],
            request: $request,
        );

        return new JsonResponse([
            'seed' => $seed,
            'values' => $values === [] ? new stdClass : $values,
            'redactedPaths' => $form->getRedactedPaths(),
        ], 200, self::SECURITY_HEADERS);
    }

    /**
     * @return array{
     *     environment: string,
     *     themes: list<string>,
     *     densities: list<string>,
     *     states: list<string>,
     *     fields: list<array{
     *         key: string,
     *         label: string,
     *         className: string,
     *         category: 'built_in'|'custom',
     *         isSensitive: bool,
     *         schema: array<string, mixed>,
     *         sampleValue: mixed,
     *         states: list<string>,
     *     }>,
     *     registeredForms: list<array{
     *         key: string,
     *         id: string,
     *         version: int,
     *         fieldCount: int,
     *         deprecatedCount: int,
     *     }>,
     * }
     */
    private function buildPayload(Request $request): array
    {
        $fields = [];
        $seenClasses = [];

        foreach ($this->builtInFields() as $index => $field) {
            $seenClasses[$field::class] = true;
            $fields[] = $this->describeField($field, 'built_in', $index + 1, $request);
        }

        $customFields = $this->registry->getFields();
        ksort($customFields);
        $seedCounter = count($fields) + 1;

        foreach ($customFields as $alias => $fieldClass) {
            if (isset($seenClasses[$fieldClass])) {
                continue;
            }

            try {
                if (! is_subclass_of($fieldClass, AbstractField::class)) {
                    continue;
                }

                $safeName = 'playground_'.(preg_replace('/[^A-Za-z0-9_]+/', '_', $alias) ?? 'custom');
                $instance = $fieldClass::make($safeName)->label((new ReflectionClass($fieldClass))->getShortName());
                $fields[] = $this->describeField($instance, 'custom', $seedCounter++, $request, $alias);
                $seenClasses[$fieldClass] = true;
            } catch (Throwable) {
                continue;
            }
        }

        $themes = [];
        foreach (ThemePreset::cases() as $preset) {
            $themes[] = $preset->value;
        }

        $densities = [];
        foreach (Density::cases() as $density) {
            $densities[] = $density->value;
        }

        return [
            'environment' => DevToolsGate::currentEnvironment($this->container),
            'themes' => $themes,
            'densities' => $densities,
            'states' => self::VISUAL_STATES,
            'fields' => $fields,
            'registeredForms' => $this->summarizeRegisteredForms(),
        ];
    }

    /**
     * @param  'built_in'|'custom'  $category
     * @return array{
     *     key: string,
     *     label: string,
     *     className: string,
     *     category: 'built_in'|'custom',
     *     isSensitive: bool,
     *     schema: array<string, mixed>,
     *     sampleValue: mixed,
     *     states: list<string>,
     * }
     */
    private function describeField(
        AbstractField $field,
        string $category,
        int $seed,
        Request $request,
        ?string $overrideKey = null,
    ): array {
        $isSensitive = $field->isRedacted() || $field->isEncrypted() || $field->isSensitive();
        $fieldName = $field->getName();

        $rawSample = $this->fakeDataGenerator->generateSampleForField(
            field: $field,
            seed: $seed,
            timezone: 'UTC',
            request: $request,
            includeRemoteSamples: false,
        );

        $preview = Redactor::redact(
            [$fieldName => $rawSample],
            $isSensitive ? [$fieldName] : [],
        );

        $shortName = (new ReflectionClass($field))->getShortName();

        return [
            'key' => $overrideKey ?? $field->getComponent(),
            'label' => $shortName,
            'className' => $field::class,
            'category' => $category,
            'isSensitive' => $isSensitive,
            'schema' => $field->toArray(['path' => $fieldName]),
            'sampleValue' => $preview[$fieldName] ?? null,
            'states' => self::VISUAL_STATES,
        ];
    }

    /**
     * @return list<AbstractField>
     */
    private function builtInFields(): array
    {
        return [
            TextInput::make('playground_text')->label('TextInput'),
            PasswordInput::make('playground_password')->label('PasswordInput'),
            Textarea::make('playground_textarea')->label('Textarea'),
            NumberInput::make('playground_number')->label('NumberInput'),
            CurrencyInput::make('playground_currency')->label('CurrencyInput'),
            HiddenInput::make('playground_hidden')->label('HiddenInput'),
            Select::make('playground_select')->label('Select')->options(['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma']),
            MultiSelect::make('playground_multi_select')->label('MultiSelect')->options(['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma']),
            Combobox::make('playground_combobox')->label('Combobox')->options(['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma']),
            Checkbox::make('playground_checkbox')->label('Checkbox'),
            CheckboxGroup::make('playground_checkbox_group')->label('CheckboxGroup')->options(['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma']),
            RadioGroup::make('playground_radio_group')->label('RadioGroup')->options(['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma']),
            Toggle::make('playground_toggle')->label('Toggle'),
            SegmentedControl::make('playground_segmented_control')->label('SegmentedControl')->options(['a' => 'Alpha', 'b' => 'Beta']),
            TagInput::make('playground_tag_input')->label('TagInput')->suggestions(['laravel', 'vue', 'tailwind']),
            DatePicker::make('playground_date')->label('DatePicker'),
            TimePicker::make('playground_time')->label('TimePicker'),
            DateTimePicker::make('playground_datetime')->label('DateTimePicker'),
            DateRangePicker::make('playground_date_range')->label('DateRangePicker'),
            FileUpload::make('playground_file')->label('FileUpload'),
            ImageUpload::make('playground_image')->label('ImageUpload'),
        ];
    }

    /**
     * @return list<array{key: string, id: string, version: int, fieldCount: int, deprecatedCount: int}>
     */
    private function summarizeRegisteredForms(): array
    {
        $all = $this->registry->all();
        ksort($all);

        $summaries = [];
        foreach (array_keys($all) as $formKey) {
            try {
                $form = $this->registry->resolve($formKey);
                $fieldCount = 0;
                $deprecatedCount = 0;
                $this->countFields($form->resolvedSchema(), $fieldCount, $deprecatedCount);

                $summaries[] = [
                    'key' => $formKey,
                    'id' => $form->id(),
                    'version' => $form->version(),
                    'fieldCount' => $fieldCount,
                    'deprecatedCount' => $deprecatedCount,
                ];
            } catch (Throwable) {
                continue;
            }
        }

        return $summaries;
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function countFields(array $nodes, int &$fieldCount, int &$deprecatedCount): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                foreach ($node->getBlocks() as $block) {
                    $this->countFields($block->getSchema(), $fieldCount, $deprecatedCount);
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $this->countFields([...$node->getChildren(), ...$node->getPivotSchema()], $fieldCount, $deprecatedCount);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $this->countFields($node->getChildren(), $fieldCount, $deprecatedCount);

                continue;
            }

            if ($node instanceof FieldContract) {
                $fieldCount++;
                if ($node instanceof AbstractField && $node->getDeprecated() !== null) {
                    $deprecatedCount++;
                }
            }
        }
    }

    private function playgroundInertiaComponent(): ?string
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $component = $this->container->make('config')->get('form-builder.dev.playground_inertia_component');

        return is_string($component) && trim($component) !== '' ? trim($component) : null;
    }

    /**
     * @param  array{
     *     environment: string,
     *     themes: list<string>,
     *     densities: list<string>,
     *     states: list<string>,
     *     fields: list<array{
     *         key: string,
     *         label: string,
     *         className: string,
     *         category: 'built_in'|'custom',
     *         isSensitive: bool,
     *         schema: array<string, mixed>,
     *         sampleValue: mixed,
     *         states: list<string>,
     *     }>,
     *     registeredForms: list<array{
     *         key: string,
     *         id: string,
     *         version: int,
     *         fieldCount: int,
     *         deprecatedCount: int,
     *     }>,
     * }  $payload
     */
    private function renderHtmlSummary(array $payload): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $env = $escape($payload['environment']);
        $fieldCount = count($payload['fields']);
        $formCount = count($payload['registeredForms']);

        $fieldRows = '';
        foreach ($payload['fields'] as $field) {
            $encoded = json_encode($field['sampleValue'], JSON_UNESCAPED_SLASHES);
            $previewJson = is_string($encoded) ? $encoded : 'null';
            $badge = $field['isSensitive'] ? ' <strong>[REDACTED]</strong>' : '';
            $fieldRows .= sprintf(
                '<tr><td>%s</td><td>%s</td><td>%s</td><td><code>%s</code>%s</td></tr>',
                $escape($field['label']),
                $escape($field['key']),
                $escape($field['category']),
                $escape($previewJson),
                $badge,
            );
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex, nofollow">
    <title>Eidos Form Builder Playground</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 2rem; color: #111827; background: #f9fafb; }
        table { border-collapse: collapse; width: 100%; background: #ffffff; border: 1px solid #e5e7eb; }
        th, td { padding: 0.5rem 0.75rem; border-bottom: 1px solid #e5e7eb; text-align: left; font-size: 0.875rem; }
        code { background: #f3f4f6; padding: 0.125rem 0.375rem; border-radius: 0.25rem; }
    </style>
</head>
<body>
    <h1>Eidos Form Builder Playground</h1>
    <p>Environment: <code>{$env}</code> &middot; Fields discovered: <strong>{$fieldCount}</strong> &middot; Registered forms: <strong>{$formCount}</strong></p>
    <p><a href="?format=json">View raw JSON payload (?format=json)</a></p>
    <p>Set <code>form-builder.dev.playground_inertia_component</code> to render the interactive Vue <code>&lt;FieldPlayground&gt;</code> page.</p>
    <table>
        <thead><tr><th>Label</th><th>Key</th><th>Category</th><th>Sample Preview</th></tr></thead>
        <tbody>{$fieldRows}</tbody>
    </table>
</body>
</html>
HTML;
    }
}
