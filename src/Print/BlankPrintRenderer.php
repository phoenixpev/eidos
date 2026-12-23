<?php

declare(strict_types=1);

namespace Eidos\Forms\Print;

use DateTimeInterface;
use Eidos\Forms\Branding\BrandingResolver;
use Eidos\Forms\Contracts\ConditionDescriberContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Drivers\Pdf\PdfManager;
use Eidos\Forms\Drivers\Pdf\PdfOptions;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\Calculated;
use Eidos\Forms\Fields\HiddenInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Renders any form schema as an empty printable HTML or PDF paper copy (zero user values ever rendered).
 */
final class BlankPrintRenderer
{
    public function __construct(
        private readonly ?SchemaSerializer $serializer = null,
        private readonly ?ConditionDescriberContract $describer = null,
        private readonly ?BrandingResolver $brandingResolver = null,
        private readonly ?Container $container = null,
    ) {}

    public function toHtml(AbstractForm $form, ?BlankPrintOptions $options = null, ?Request $request = null): string
    {
        $viewData = $this->buildViewData($form, $options ?? BlankPrintOptions::fromConfig(), $request, forPdf: false);

        return $this->renderBlankView($viewData);
    }

    public function toPdf(AbstractForm $form, ?BlankPrintOptions $options = null, ?Request $request = null): string
    {
        $resolvedOptions = $options ?? BlankPrintOptions::fromConfig();
        $viewData = $this->buildViewData($form, $resolvedOptions, $request, forPdf: true);
        $container = $this->resolveContainer();
        $html = $this->renderBlankView($viewData);

        /** @var PdfManager $pdfManager */
        $pdfManager = $container->make(PdfManager::class);
        $driverName = $resolvedOptions->getPdfDriver();
        /** @var PdfDriverContract $driver */
        $driver = $driverName !== null ? $pdfManager->driver($driverName) : $pdfManager->driver();

        $pdfOptions = PdfOptions::fromConfig([
            'paper' => $resolvedOptions->getPaper(),
            'orientation' => 'portrait',
            'title' => is_string($viewData['title']) ? $viewData['title'] : $form->id(),
            'filename' => "{$form->id()}-blank.pdf",
        ]);

        return $driver->render($html, $pdfOptions);
    }

    public function signedUrl(
        AbstractForm $form,
        DateTimeInterface $expires,
        string $format = 'html',
        bool $guest = false,
        ?string $locale = null,
        int|string|null $tenantId = null,
    ): string {
        $normalizedFormat = strtolower(trim($format)) === 'pdf' ? 'pdf' : 'html';
        $params = [
            'formKey' => $form->id(),
            'format' => $normalizedFormat,
        ];

        if ($guest) {
            $params['guest'] = '1';
        }

        if ($locale !== null && trim($locale) !== '') {
            $params['locale'] = trim($locale);
        }

        if ($tenantId !== null && (string) $tenantId !== '') {
            $params['tenant'] = (string) $tenantId;
        }

        return URL::temporarySignedRoute('form-builder.print.blank', $expires, $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildViewData(
        AbstractForm $form,
        BlankPrintOptions $options,
        ?Request $request = null,
        bool $forPdf = false,
    ): array {
        $container = $this->resolveContainer();
        $serializer = $this->serializer ?? ($container->bound(SchemaSerializer::class) ? $container->make(SchemaSerializer::class) : new SchemaSerializer($container));
        $tenantId = (new TenantContext($container))->resolve($request, enforceStrict: false);

        $locale = $options->getLocale() ?? $this->resolveLocale($container);
        $dir = $this->isRtlLocale($locale) ? 'rtl' : 'ltr';

        $viewer = $options->isGuest() ? null : ($options->getUser() ?? $request?->user());
        $authContext = [
            'user' => $viewer,
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $effective = $serializer->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $tenantId,
            resolveTenant: false,
        );

        $nodes = $this->applyBlankPrintSchemaHook($form, $effective['nodes']);
        $schemaIndex = $this->buildSchemaIndex($nodes, $options->getNumbering());

        $sections = [];
        $flatCounter = 0;
        $sectionCounter = 0;
        $this->buildSections(
            nodes: $nodes,
            authContext: $authContext,
            options: $options,
            form: $form,
            tenantId: $tenantId,
            locale: $locale,
            schemaIndex: $schemaIndex,
            sections: $sections,
            currentSectionIndex: null,
            sectionCounter: $sectionCounter,
            flatCounter: $flatCounter,
            itemCounter: 0,
            prefix: null,
        );

        $branding = $this->resolvePrintBranding($form, $tenantId, $forPdf);
        $title = $this->resolveFormTitle($effective['config'], $form->id());

        return [
            'formKey' => $form->id(),
            'title' => $title,
            'paper' => $options->getPaper(),
            'locale' => $locale,
            'dir' => $dir,
            'numbering' => $options->getNumbering()->value,
            'sections' => $sections,
            'branding' => $branding,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return list<NodeContract>
     */
    private function applyBlankPrintSchemaHook(object $form, array $nodes): array
    {
        if (! method_exists($form, 'blankPrintSchema')) {
            return $nodes;
        }

        $adjusted = $form->blankPrintSchema($nodes);

        return is_array($adjusted) ? array_values($adjusted) : $nodes;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $schemaIndex
     * @param  list<array<string, mixed>>  $sections
     */
    private function buildSections(
        array $nodes,
        array $authContext,
        BlankPrintOptions $options,
        AbstractForm $form,
        int|string|null $tenantId,
        string $locale,
        array $schemaIndex,
        array &$sections,
        ?int $currentSectionIndex,
        int &$sectionCounter,
        int &$flatCounter,
        int $itemCounter,
        ?string $prefix,
    ): void {
        foreach ($nodes as $node) {
            if (! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext)) {
                continue;
            }

            if ($this->isExcludedFromBlankPrint($node)) {
                continue;
            }

            if ($node instanceof Repeater) {
                $targetSection = $this->ensureSection($sections, $currentSectionIndex, null, null, null, $sectionCounter, $schemaIndex, $options, $locale);
                $flatCounter++;
                $itemCounter++;
                $number = $this->formatNumber($options->getNumbering(), $sectionCounter, $itemCounter, $flatCounter);
                $repeaterPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $rows = max($options->getRepeaterRows(), $this->readMinItems($node));
                $conditionalNote = $this->conditionalNoteFor($node, $schemaIndex, $options, $locale);
                $childItems = [];
                $subCounter = 0;

                foreach ($node->getChildren() as $child) {
                    if (! CapabilityAllowlistCollector::nodeCanBeSeen($child, $authContext) || $this->isExcludedFromBlankPrint($child)) {
                        continue;
                    }

                    if ($child instanceof FieldContract) {
                        $subCounter++;
                        $childPath = CapabilityAllowlistCollector::joinPath($repeaterPath, $child->getName());
                        $childItems[] = $this->describeField(
                            field: $child,
                            path: $childPath,
                            number: null,
                            options: $options,
                            form: $form,
                            tenantId: $tenantId,
                            viewer: $authContext['user'] ?? null,
                            locale: $locale,
                            schemaIndex: $schemaIndex,
                        );
                    }
                }

                $sections[$targetSection]['items'][] = [
                    'kind' => 'repeater',
                    'number' => $number,
                    'path' => $repeaterPath,
                    'label' => $this->resolvePipedLabel($node->getLabel() ?? $node->getName(), $schemaIndex),
                    'hint' => $node->getDescription(),
                    'rows' => $rows,
                    'fields' => $childItems,
                    'note' => $conditionalNote,
                ];

                continue;
            }

            if ($node instanceof ContainerContract) {
                $isSectionLike = $node instanceof Step || in_array($this->readComponent($node), ['section', 'task', 'task_group'], true);
                if ($isSectionLike) {
                    $sectionCounter++;
                    $newIndex = count($sections);
                    $heading = method_exists($node, 'getLabel') && is_string($node->getLabel()) && $node->getLabel() !== ''
                        ? $this->resolvePipedLabel($node->getLabel(), $schemaIndex)
                        : $node->getName();
                    $description = method_exists($node, 'getDescription') && is_string($node->getDescription())
                        ? $node->getDescription()
                        : null;
                    $sectionNotes = [];
                    $condNote = $this->conditionalNoteFor($node, $schemaIndex, $options, $locale);
                    if ($condNote !== null) {
                        $sectionNotes[] = $condNote;
                    }
                    if ($node instanceof Step && $options->shouldIncludeConditionalNotes()) {
                        $describer = $this->resolveDescriber();
                        if ($describer instanceof ConditionDescriber) {
                            foreach ($node->getJumpRules() as $jumpRule) {
                                $jumpArray = [
                                    'type' => $jumpRule['type'],
                                    'when' => $jumpRule['when']->toArray(),
                                ];
                                if ($jumpRule['type'] === 'jump') {
                                    $jumpArray['target'] = $jumpRule['target'];
                                }
                                $described = $describer->describeJumpRule($jumpArray, $schemaIndex, $locale);
                                if ($described !== null) {
                                    $sectionNotes[] = $described;
                                }
                            }
                        }
                    }

                    $hasLeadingNumber = preg_match('/\A\d+(?:\.\d+)*\.\s+/', ltrim($heading)) === 1;
                    $sections[$newIndex] = [
                        'number' => ($options->getNumbering() === NumberingStyle::Hierarchical && ! $hasLeadingNumber) ? (string) $sectionCounter : null,
                        'heading' => $heading,
                        'description' => $description,
                        'notes' => $sectionNotes,
                        'items' => [],
                    ];

                    $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                    $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                        ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                        : $prefix;

                    $localItemCounter = 0;
                    $this->buildSections(
                        nodes: $node->getChildren(),
                        authContext: $authContext,
                        options: $options,
                        form: $form,
                        tenantId: $tenantId,
                        locale: $locale,
                        schemaIndex: $schemaIndex,
                        sections: $sections,
                        currentSectionIndex: $newIndex,
                        sectionCounter: $sectionCounter,
                        flatCounter: $flatCounter,
                        itemCounter: $localItemCounter,
                        prefix: $nextPrefix,
                    );

                    continue;
                }

                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->buildSections(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    options: $options,
                    form: $form,
                    tenantId: $tenantId,
                    locale: $locale,
                    schemaIndex: $schemaIndex,
                    sections: $sections,
                    currentSectionIndex: $currentSectionIndex,
                    sectionCounter: $sectionCounter,
                    flatCounter: $flatCounter,
                    itemCounter: $itemCounter,
                    prefix: $nextPrefix,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            if ($node instanceof HiddenInput) {
                continue;
            }

            $targetSection = $this->ensureSection($sections, $currentSectionIndex, null, null, null, $sectionCounter, $schemaIndex, $options, $locale);
            $flatCounter++;
            $itemCounter++;
            $number = $this->formatNumber($options->getNumbering(), $sectionCounter, $itemCounter, $flatCounter);
            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());

            $sections[$targetSection]['items'][] = $this->describeField(
                field: $node,
                path: $path,
                number: $number,
                options: $options,
                form: $form,
                tenantId: $tenantId,
                viewer: $authContext['user'] ?? null,
                locale: $locale,
                schemaIndex: $schemaIndex,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $schemaIndex
     * @return array<string, mixed>
     */
    private function describeField(
        FieldContract $field,
        string $path,
        ?string $number,
        BlankPrintOptions $options,
        AbstractForm $form,
        int|string|null $tenantId,
        mixed $viewer,
        string $locale,
        array $schemaIndex,
    ): array {
        $component = $field->getComponent();
        $rawLabel = $field instanceof AbstractField ? $field->getLabel() : $field->getName();
        $label = $this->resolvePipedLabel($rawLabel, $schemaIndex);
        $hint = $field instanceof AbstractField ? $field->getHint() : null;
        $note = $this->conditionalNoteFor($field, $schemaIndex, $options, $locale);
        $prefix = $field instanceof AbstractField ? $field->getPrefix() : null;
        $suffix = $field instanceof AbstractField ? $field->getSuffix() : null;
        $override = $this->readBlankPrintOverride($field);

        $item = [
            'kind' => 'text',
            'number' => $number,
            'path' => $path,
            'label' => $label,
            'hint' => $hint !== null ? $this->resolvePipedLabel($hint, $schemaIndex) : null,
            'note' => $note,
            'prefix' => $prefix,
            'suffix' => $suffix,
            'lines' => 1,
            'comb' => 0,
            'options' => [],
            'datePattern' => ['DD', 'MM', 'YYYY'],
        ];

        if ($field instanceof Calculated || ($field instanceof AbstractField && $field->getFormula() !== null)) {
            $item['kind'] = 'calculated';

            return $item;
        }

        if (isset($override['comb']) && is_int($override['comb']) && $override['comb'] > 0) {
            $item['kind'] = 'comb';
            $item['comb'] = min(40, $override['comb']);

            return $item;
        }

        if ($field instanceof AbstractOptionField) {
            $multi = in_array($component, ['checkbox_group', 'multi_select', 'tree_select'], true);
            $remoteProvider = $field->getOptionProvider();

            if ($remoteProvider !== null) {
                $remoteConfig = $override['remoteMode'] ?? $options->getRemoteOptions();
                if ($remoteConfig instanceof BlankOptions && $remoteConfig->mode !== BlankOptions::MODE_WRITE_IN) {
                    $fetched = $this->fetchRemoteOptions(
                        provider: $remoteProvider,
                        limit: $remoteConfig->limit,
                        form: $form,
                        path: $path,
                        tenantId: $tenantId,
                        viewer: $viewer,
                        locale: $locale,
                    );
                    if ($fetched !== []) {
                        $item['kind'] = $multi ? 'options_multi' : 'options_single';
                        $item['options'] = $fetched;

                        return $item;
                    }
                }

                $item['kind'] = 'text';
                $item['lines'] = 1;

                return $item;
            }

            $staticOptions = array_map(
                static fn (OptionItem $opt): array => [
                    'value' => (string) $opt->value,
                    'label' => $opt->label,
                ],
                $field->getOptions(),
            );
            $item['kind'] = $multi ? 'options_multi' : 'options_single';
            $item['options'] = $staticOptions;

            return $item;
        }

        if ($component === 'textarea' || $component === 'markdown_editor' || $component === 'rich_text' || $component === 'code_editor') {
            $item['kind'] = 'textarea';
            $rows = isset($override['lines']) && is_int($override['lines']) && $override['lines'] > 0
                ? $override['lines']
                : $this->readIntProp($field, 'getRows', 4);
            $item['lines'] = max(1, min(30, $rows));

            return $item;
        }

        if (in_array($component, ['date_picker', 'date'], true)) {
            $item['kind'] = 'date_comb';
            $item['datePattern'] = str_starts_with(strtolower($locale), 'en-us') ? ['MM', 'DD', 'YYYY'] : ['DD', 'MM', 'YYYY'];

            return $item;
        }

        if (in_array($component, ['file_upload', 'image_upload', 'camera_capture', 'audio_recorder', 'video_recorder'], true)) {
            $item['kind'] = 'file';

            return $item;
        }

        if ($component === 'signature' || $component === 'signature_field') {
            $item['kind'] = 'signature';

            return $item;
        }

        if (in_array($component, ['checkbox', 'toggle'], true)) {
            $item['kind'] = 'options_multi';
            $item['options'] = [['value' => '1', 'label' => $label]];

            return $item;
        }

        if (in_array($component, ['number', 'currency', 'unit_number'], true)) {
            $item['kind'] = 'number';

            return $item;
        }

        $maxLength = $this->readIntProp($field, 'getMaxLength', 0);
        $lines = isset($override['lines']) && is_int($override['lines']) && $override['lines'] > 0
            ? $override['lines']
            : ($maxLength > 60 ? min(10, (int) ceil($maxLength / 60)) : 1);
        $item['lines'] = max(1, $lines);

        return $item;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function fetchRemoteOptions(
        OptionProviderContract|string $provider,
        int $limit,
        AbstractForm $form,
        string $path,
        int|string|null $tenantId,
        mixed $viewer,
        string $locale,
    ): array {
        try {
            $container = $this->resolveContainer();
            $instance = $provider instanceof OptionProviderContract
                ? $provider
                : $container->make($provider);

            if (! $instance instanceof OptionProviderContract) {
                return [];
            }

            $user = $viewer instanceof Authenticatable ? $viewer : null;
            $optionContext = new OptionContext(
                formId: $form->id(),
                fieldPath: $path,
                tenantId: $tenantId,
                user: $user,
                locale: $locale,
            );
            $collection = $instance->search(new OptionQuery(
                search: '',
                page: 1,
                perPage: max(1, min(500, $limit)),
                context: $optionContext,
                locale: $locale,
            ));

            return array_map(
                static fn (OptionItem $opt): array => [
                    'value' => (string) $opt->value,
                    'label' => $opt->label,
                ],
                $collection->items,
            );
        } catch (Throwable $exception) {
            if ($this->resolveContainer()->bound('log')) {
                Log::warning('Blank print ListTop option lookup failed; falling back to write-in.', [
                    'form_id' => $form->id(),
                    'field_path' => $path,
                    'exception' => $exception::class,
                ]);
            }

            return [];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @param  array<string, mixed>  $schemaIndex
     */
    private function ensureSection(
        array &$sections,
        ?int $currentIndex,
        ?string $heading,
        ?string $description,
        ?string $note,
        int &$sectionCounter,
        array $schemaIndex,
        BlankPrintOptions $options,
        string $locale,
    ): int {
        unset($schemaIndex, $options, $locale);

        if ($currentIndex !== null && isset($sections[$currentIndex])) {
            return $currentIndex;
        }

        if ($sections !== []) {
            return count($sections) - 1;
        }

        $sectionCounter++;
        $sections[] = [
            'number' => null,
            'heading' => $heading,
            'description' => $description,
            'notes' => $note !== null ? [$note] : [],
            'items' => [],
        ];

        return 0;
    }

    /**
     * @param  array<string, mixed>  $schemaIndex
     */
    private function conditionalNoteFor(NodeContract $node, array $schemaIndex, BlankPrintOptions $options, string $locale): ?string
    {
        if (! $options->shouldIncludeConditionalNotes()) {
            return null;
        }

        $raw = $node->toArray([]);
        $visibleAst = $raw['conditions']['visible'] ?? null;
        if (! is_array($visibleAst) || $visibleAst === []) {
            return null;
        }

        /** @var array<string, mixed> $visibleAst */
        return $this->resolveDescriber()->describe($visibleAst, $schemaIndex, $locale);
    }

    /**
     * Replace `{{ field | fallback:"..." }}` placeholders in blank forms safely without user values.
     *
     * @param  array<string, mixed>  $schemaIndex
     */
    private function resolvePipedLabel(string $template, array $schemaIndex): string
    {
        if (! str_contains($template, '{{')) {
            return $template;
        }

        $numbers = is_array($schemaIndex['numbers'] ?? null) ? $schemaIndex['numbers'] : [];

        $replaced = preg_replace_callback(
            '/\{\{\s*([^}|]+?)(?:\s*\|\s*fallback\s*:\s*["\']([^"\']*)["\'])?\s*\}\}/',
            static function (array $matches) use ($numbers): string {
                $fallback = $matches[2] ?? '';
                if ($fallback !== '') {
                    return $fallback;
                }

                $fieldRef = trim($matches[1]);
                $questionNumber = $numbers[$fieldRef] ?? null;

                return is_string($questionNumber) && $questionNumber !== ''
                    ? "[answer to question {$questionNumber}]"
                    : "[answer to {$fieldRef}]";
            },
            $template,
        );

        return $replaced ?? $template;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return array{nodes: list<array<string, mixed>>, numbers: array<string, string>}
     */
    private function buildSchemaIndex(array $nodes, NumberingStyle $style): array
    {
        $serialized = [];
        $numbers = [];
        $sectionNum = 0;
        $flatNum = 0;
        $this->indexNodes($nodes, $style, $sectionNum, $flatNum, $serialized, $numbers);

        return [
            'nodes' => $serialized,
            'numbers' => $numbers,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  list<array<string, mixed>>  $serialized
     * @param  array<string, string>  $numbers
     */
    private function indexNodes(
        array $nodes,
        NumberingStyle $style,
        int &$sectionNum,
        int &$flatNum,
        array &$serialized,
        array &$numbers,
    ): void {
        $itemNum = 0;
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $isSectionLike = $node instanceof Step || in_array($this->readComponent($node), ['section', 'task', 'task_group'], true);
                if ($isSectionLike) {
                    $sectionNum++;
                }

                $children = [];
                $this->indexNodes($node->getChildren(), $style, $sectionNum, $flatNum, $children, $numbers);
                $entry = $node->toArray([]);
                $entry['children'] = $children;
                $serialized[] = $entry;

                continue;
            }

            if ($node instanceof FieldContract && ! $node instanceof HiddenInput) {
                $flatNum++;
                $itemNum++;
                $number = $this->formatNumber($style, $sectionNum, $itemNum, $flatNum);
                $entry = $node->toArray([]);
                if ($number !== null) {
                    $entry['number'] = $number;
                    $numbers[$node->getName()] = $number;
                    if ($node->getPath() !== '') {
                        $numbers[$node->getPath()] = $number;
                    }
                }
                $serialized[] = $entry;
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolvePrintBranding(AbstractForm $form, int|string|null $tenantId, bool $forPdf): ?array
    {
        $container = $this->resolveContainer();
        $resolver = $this->brandingResolver ?? ($container->bound(BrandingResolver::class) ? $container->make(BrandingResolver::class) : new BrandingResolver($container));

        $branding = $resolver->resolve($form, $tenantId);
        if ($branding === null) {
            return null;
        }

        // PDF renderers must omit inline data:image/svg+xml logos to prevent SVG parser abuse.
        if ($forPdf && isset($branding['logo']['url']) && is_string($branding['logo']['url']) && str_starts_with(strtolower($branding['logo']['url']), 'data:image/svg+xml')) {
            $branding['logo'] = null;
        }

        return $branding;
    }

    private function formatNumber(NumberingStyle $style, int $section, int $item, int $flat): ?string
    {
        return match ($style) {
            NumberingStyle::None => null,
            NumberingStyle::Flat => (string) $flat,
            NumberingStyle::Hierarchical => $section > 0 ? "{$section}.{$item}" : (string) $flat,
        };
    }

    private function resolveDescriber(): ConditionDescriberContract
    {
        if ($this->describer !== null) {
            return $this->describer;
        }

        $container = $this->resolveContainer();
        if ($container->bound(ConditionDescriberContract::class)) {
            return $container->make(ConditionDescriberContract::class);
        }

        return new ConditionDescriber;
    }

    private function isExcludedFromBlankPrint(object $node): bool
    {
        if (! method_exists($node, 'isExcludedFromBlankPrint')) {
            return false;
        }

        return $node->isExcludedFromBlankPrint() === true;
    }

    /**
     * @return array<string, mixed>
     */
    private function readBlankPrintOverride(object $node): array
    {
        if (! method_exists($node, 'getBlankPrintOptions')) {
            return [];
        }

        $raw = $node->getBlankPrintOptions();

        return is_array($raw) ? $raw : [];
    }

    private function readComponent(object $node): string
    {
        if (! method_exists($node, 'getComponent')) {
            return '';
        }

        $value = $node->getComponent();

        return is_string($value) ? $value : '';
    }

    private function readMinItems(object $node): int
    {
        if (! method_exists($node, 'getMinItems')) {
            return 0;
        }

        $value = $node->getMinItems();

        return is_int($value) && $value > 0 ? $value : 0;
    }

    private function readIntProp(object $node, string $method, int $default): int
    {
        if (! method_exists($node, $method)) {
            return $default;
        }

        $value = $node->{$method}();

        return is_int($value) && $value > 0 ? $value : $default;
    }

    private function resolveFormTitle(object $config, string $fallback): string
    {
        if (method_exists($config, 'getTitle')) {
            $title = $config->getTitle();
            if (is_string($title) && trim($title) !== '') {
                return trim($title);
            }
        }

        return ucwords(str_replace(['-', '_'], ' ', $fallback));
    }

    /**
     * @param  array<string, mixed>  $viewData
     */
    private function renderBlankView(array $viewData): string
    {
        /** @var Factory $viewFactory */
        $viewFactory = $this->resolveContainer()->make('view');

        return $this->renderPackageView(
            $viewFactory,
            'form-builder::print.blank',
            dirname(__DIR__, 2).'/resources/views/print/blank.blade.php',
            $viewData,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderPackageView(Factory $views, string $viewName, string $fallbackPath, array $data): string
    {
        return $views->exists($viewName)
            ? $views->make($viewName, $data)->render()
            : $views->file($fallbackPath, $data)->render();
    }

    private function resolveLocale(Container $container): string
    {
        if ($container->bound('translator')) {
            $locale = $container->make('translator')->getLocale();
            if ($locale !== '') {
                return $locale;
            }
        }

        return 'en';
    }

    private function isRtlLocale(string $locale): bool
    {
        $base = strtolower(explode('-', $locale)[0]);
        $rtl = ['ar', 'he', 'fa', 'ur'];
        if (function_exists('config')) {
            $configured = config('form-builder.i18n.rtl_locales', $rtl);
            if (is_array($configured)) {
                $rtl = array_values(array_filter(array_map(
                    static fn (mixed $v): string => is_string($v) ? strtolower(trim($v)) : '',
                    $configured,
                )));
            }
        }

        return in_array($base, $rtl, true) || in_array(strtolower($locale), $rtl, true);
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
