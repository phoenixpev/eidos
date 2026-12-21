<?php

declare(strict_types=1);

namespace Eidos\Forms\Testing;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\ProvidesFakeData;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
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
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Random\Engine\Mt19937;
use Random\Randomizer;
use ReflectionClass;
use ReflectionObject;
use Throwable;

final class FakeDataGenerator
{
    public const string DETERMINISTIC_ANCHOR_DATE = '2026-06-15';

    /** @var list<string> */
    private const array WORDS = [
        'sample', 'draft', 'project', 'review', 'notes', 'client', 'order', 'status',
        'update', 'launch', 'report', 'summary', 'target', 'budget', 'window', 'record',
    ];

    public function __construct(
        private readonly ?Container $container = null,
    ) {}

    /**
     * Generate deterministic, constraint-aware sample data for all visible editable fields.
     *
     * @param  array<array-key, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function generate(
        AbstractForm $form,
        ?int $seed = null,
        array $overrides = [],
        ?Request $request = null,
        bool $includeRemoteSamples = true,
    ): array {
        $effectiveSeed = $seed ?? random_int(1, 2147483647);
        $randomizer = new Randomizer(new Mt19937($effectiveSeed));
        $timezone = $form->getConfig()->getTimezone();
        $anchor = $seed !== null
            ? (CarbonImmutable::createFromFormat('Y-m-d', self::DETERMINISTIC_ANCHOR_DATE, $timezone) ?? CarbonImmutable::now($timezone))->startOfDay()
            : CarbonImmutable::now($timezone)->startOfDay();

        $authContext = [
            'user' => $request?->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
        ];

        $state = [];
        /** @var array<string, true> $lockedPaths */
        $lockedPaths = [];
        foreach ($overrides as $key => $value) {
            if (is_string($key) && str_contains($key, '.')) {
                PathResolver::set($state, $key, $value);
                $lockedPaths[$key] = true;
            } else {
                $state[$key] = $value;
                $lockedPaths[(string) $key] = true;
            }
        }

        $nodes = $form->resolvedSchema();
        /** @var array<string, true> $populatedPaths */
        $populatedPaths = [];
        /** @var list<array{path: string, field: AbstractField}> $activeFields */
        $activeFields = [];

        for ($pass = 0; $pass < 3; $pass++) {
            $changed = false;
            $activeFields = [];

            $this->populateNodes(
                nodes: $nodes,
                form: $form,
                rootState: $state,
                currentScopeState: $state,
                prefix: '',
                frames: [],
                authContext: $authContext,
                request: $request,
                randomizer: $randomizer,
                anchor: $anchor,
                includeRemoteSamples: $includeRemoteSamples,
                lockedPaths: $lockedPaths,
                populatedPaths: $populatedPaths,
                activeFields: $activeFields,
                changed: $changed,
            );

            if (! $changed) {
                break;
            }
        }

        $this->syncConfirmedAndSameRules($activeFields, $state, $lockedPaths);

        return $state;
    }

    /**
     * Generate a deterministic sample value for a standalone field (reused by PlaygroundController).
     */
    public function generateSampleForField(
        AbstractField $field,
        int $seed = 1,
        ?string $timezone = 'UTC',
        ?Request $request = null,
        bool $includeRemoteSamples = false,
    ): mixed {
        $randomizer = new Randomizer(new Mt19937($seed));
        $tz = $timezone !== null && $timezone !== '' ? $timezone : 'UTC';
        $anchor = (CarbonImmutable::createFromFormat('Y-m-d', self::DETERMINISTIC_ANCHOR_DATE, $tz) ?? CarbonImmutable::now($tz))->startOfDay();

        return $this->generateFieldValue(
            field: $field,
            fieldPath: $field->getName(),
            formId: null,
            state: [],
            request: $request,
            randomizer: $randomizer,
            anchor: $anchor,
            includeRemoteSamples: $includeRemoteSamples,
            explicitSeed: $seed,
        );
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $rootState
     * @param  array<string, mixed>  $currentScopeState
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $authContext
     * @param  array<string, true>  $lockedPaths
     * @param  array<string, true>  $populatedPaths
     * @param  list<array{path: string, field: AbstractField}>  $activeFields
     */
    private function populateNodes(
        array $nodes,
        AbstractForm $form,
        array &$rootState,
        array &$currentScopeState,
        string $prefix,
        array $frames,
        array $authContext,
        ?Request $request,
        Randomizer $randomizer,
        CarbonImmutable $anchor,
        bool $includeRemoteSamples,
        array $lockedPaths,
        array &$populatedPaths,
        array &$activeFields,
        bool &$changed,
    ): void {
        $nodeContext = [
            ...$authContext,
            HiddenStateCleaner::CONTEXT_FRAMES_KEY => $frames,
        ];

        foreach ($nodes as $node) {
            if ($node instanceof AbstractDisplayElement) {
                continue;
            }

            if ($node instanceof ContainerContract) {
                if ($node instanceof AbstractContainer) {
                    if (! $node->canBeSeen($authContext) || ! $node->canBeEdited($authContext)) {
                        continue;
                    }

                    if ($node->isDisabled() || $node->isReadonly()) {
                        continue;
                    }

                    if (! $node->isVisible($rootState, $nodeContext)) {
                        continue;
                    }
                }

                if ($node instanceof BlockBuilder) {
                    $builderPath = $this->joinPath($prefix, $node->getName());
                    if ($this->isPathLocked($builderPath, $lockedPaths, $rootState, $currentScopeState, $prefix !== '' && $frames !== [])) {
                        continue;
                    }

                    if (isset($populatedPaths[$builderPath])) {
                        continue;
                    }

                    $targetCount = $this->resolveCount($node->getMinItems(), $node->getMaxItems(), allowZeroDefault: true);
                    $items = [];
                    $availableBlocks = [];
                    foreach ($node->getBlocks() as $block) {
                        if ($block->canBeSeen($authContext)) {
                            $availableBlocks[] = $block;
                        }
                    }

                    if ($targetCount > 0 && $availableBlocks !== []) {
                        for ($i = 0; $i < $targetCount; $i++) {
                            $block = $availableBlocks[$i % count($availableBlocks)];
                            $rowData = [];
                            $dummyPopulated = [];
                            $dummyActive = [];
                            $dummyChanged = false;
                            $rowFrames = [...$frames, $rowData];

                            $this->populateNodes(
                                nodes: $block->getSchema(),
                                form: $form,
                                rootState: $rootState,
                                currentScopeState: $rowData,
                                prefix: '',
                                frames: $rowFrames,
                                authContext: $authContext,
                                request: $request,
                                randomizer: $randomizer,
                                anchor: $anchor,
                                includeRemoteSamples: $includeRemoteSamples,
                                lockedPaths: [],
                                populatedPaths: $dummyPopulated,
                                activeFields: $dummyActive,
                                changed: $dummyChanged,
                            );

                            $items[] = [
                                $node->getTypeKey() => $block->getType(),
                                $node->getDataKey() => $rowData,
                            ];
                        }
                    }

                    $this->setScopedValue($rootState, $currentScopeState, $builderPath, $items, $frames !== []);
                    $populatedPaths[$builderPath] = true;
                    $changed = true;

                    continue;
                }

                if ($node instanceof Repeater) {
                    $inParentRepeater = $frames !== [];
                    $repeaterPath = $this->joinPath($prefix, $node->getName());
                    $relativeName = $inParentRepeater
                        ? $this->relativeRowPath($prefix, $node->getName(), $repeaterPath)
                        : $repeaterPath;

                    $existing = $inParentRepeater
                        ? PathResolver::get($currentScopeState, $relativeName)
                        : PathResolver::get($rootState, $repeaterPath);

                    $hasOverride = isset($lockedPaths[$repeaterPath]) || ($inParentRepeater && isset($lockedPaths[$relativeName]));
                    $rows = is_array($existing) && array_is_list($existing) ? $existing : null;

                    if ($rows === null) {
                        if ($hasOverride) {
                            continue;
                        }

                        $rowCount = $this->resolveCount($node->getMinItems(), $node->getMaxItems(), allowZeroDefault: false);
                        $rows = array_fill(0, $rowCount, []);
                        $changed = true;
                    }

                    $childNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                    $updatedRows = [];
                    foreach ($rows as $rowIndex => $row) {
                        if (! is_array($row)) {
                            $updatedRows[] = $row;

                            continue;
                        }

                        /** @var array<string, mixed> $rowState */
                        $rowState = $row;
                        $rowPopulatedKey = "{$repeaterPath}.{$rowIndex}";
                        $rowFrames = [...$frames, $rowState];
                        $rowActiveFields = [];

                        $this->populateNodes(
                            nodes: $childNodes,
                            form: $form,
                            rootState: $rootState,
                            currentScopeState: $rowState,
                            prefix: $rowPopulatedKey,
                            frames: $rowFrames,
                            authContext: $authContext,
                            request: $request,
                            randomizer: $randomizer,
                            anchor: $anchor,
                            includeRemoteSamples: $includeRemoteSamples,
                            lockedPaths: $lockedPaths,
                            populatedPaths: $populatedPaths,
                            activeFields: $rowActiveFields,
                            changed: $changed,
                        );

                        $rowLockedPaths = $this->extractRowLockedPaths($lockedPaths, $rowPopulatedKey);
                        $this->syncConfirmedAndSameRules($rowActiveFields, $rowState, $rowLockedPaths);

                        $updatedRows[] = $rowState;
                    }

                    $this->setScopedValue(
                        $rootState,
                        $currentScopeState,
                        $frames !== [] ? $relativeName : $repeaterPath,
                        $updatedRows,
                        $frames !== [],
                    );
                    $populatedPaths[$repeaterPath] = true;

                    continue;
                }

                $nextPrefix = $prefix;
                if ($node instanceof Group && $node->getPrefix() !== null && $node->getPrefix() !== '') {
                    $nextPrefix = $this->joinPath($prefix, $node->getPrefix());
                }

                $this->populateNodes(
                    nodes: $node->getChildren(),
                    form: $form,
                    rootState: $rootState,
                    currentScopeState: $currentScopeState,
                    prefix: $nextPrefix,
                    frames: $frames,
                    authContext: $authContext,
                    request: $request,
                    randomizer: $randomizer,
                    anchor: $anchor,
                    includeRemoteSamples: $includeRemoteSamples,
                    lockedPaths: $lockedPaths,
                    populatedPaths: $populatedPaths,
                    activeFields: $activeFields,
                    changed: $changed,
                );

                continue;
            }

            if (! $node instanceof AbstractField) {
                continue;
            }

            if (! $node->canBeSeen($authContext) || ! $node->canBeEdited($authContext)) {
                continue;
            }

            if ($node->isDisabled() || $node->isReadonly() || $node->getFormula() !== null) {
                continue;
            }

            if (! $node->isVisible($rootState, $nodeContext)) {
                continue;
            }

            $trackingPath = $this->joinPath($prefix, $node->getName());
            $inRepeater = $frames !== [];
            $localKey = $node->getName();
            if ($inRepeater) {
                $localKey = $this->relativeRowPath($prefix, $node->getName(), $trackingPath);
            }

            $activeFields[] = [
                'path' => $inRepeater ? $localKey : $trackingPath,
                'field' => $node,
            ];

            if (isset($lockedPaths[$trackingPath]) || isset($populatedPaths[$trackingPath])) {
                continue;
            }

            if ($inRepeater && PathResolver::exists($currentScopeState, $localKey)) {
                $populatedPaths[$trackingPath] = true;

                continue;
            }

            if (! $inRepeater && PathResolver::exists($rootState, $trackingPath)) {
                $populatedPaths[$trackingPath] = true;

                continue;
            }

            $value = $this->generateFieldValue(
                field: $node,
                fieldPath: $trackingPath,
                formId: $form->id(),
                state: $rootState,
                request: $request,
                randomizer: $randomizer,
                anchor: $anchor,
                includeRemoteSamples: $includeRemoteSamples,
            );

            $this->setScopedValue(
                $rootState,
                $currentScopeState,
                $inRepeater ? $localKey : $trackingPath,
                $value,
                $inRepeater,
            );

            // Keep active repeater frame aligned for subsequent sibling conditions in the same pass.
            if ($inRepeater) {
                $lastFrameIdx = count($frames) - 1;
                $frames[$lastFrameIdx] = $currentScopeState;
                $nodeContext[HiddenStateCleaner::CONTEXT_FRAMES_KEY] = $frames;
            }

            $populatedPaths[$trackingPath] = true;
            $changed = true;
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function generateFieldValue(
        AbstractField $field,
        string $fieldPath,
        ?string $formId,
        array $state,
        ?Request $request,
        Randomizer $randomizer,
        CarbonImmutable $anchor,
        bool $includeRemoteSamples,
        ?int $explicitSeed = null,
    ): mixed {
        if ($field instanceof ProvidesFakeData) {
            return $field->generateFakeValue(
                $explicitSeed ?? $randomizer->getInt(1, 2147483647),
                [
                    'fieldPath' => $fieldPath,
                    'formId' => $formId,
                    'state' => $state,
                    'request' => $request,
                ],
            );
        }

        if ($field instanceof PasswordInput) {
            return $this->generatePassword($field, $randomizer);
        }

        if ($field instanceof TextInput) {
            return $this->generateText($field, $randomizer);
        }

        if ($field instanceof Textarea) {
            return $this->generateTextarea($field, $randomizer);
        }

        if ($field instanceof NumberInput) {
            return $this->generateNumber($field, $randomizer);
        }

        if ($field instanceof CurrencyInput) {
            return $this->generateCurrency($field, $randomizer);
        }

        if ($field instanceof HiddenInput) {
            return $this->generateHidden($field, $randomizer);
        }

        if ($field instanceof Select || $field instanceof RadioGroup || $field instanceof SegmentedControl) {
            return $this->generateSingleOption($field, $fieldPath, $formId, $state, $request, $randomizer, $includeRemoteSamples);
        }

        if ($field instanceof MultiSelect || $field instanceof CheckboxGroup) {
            return $this->generateMultiOption($field, $fieldPath, $formId, $state, $request, $randomizer, $includeRemoteSamples);
        }

        if ($field instanceof Combobox) {
            return $this->generateCombobox($field, $fieldPath, $formId, $state, $request, $randomizer, $includeRemoteSamples);
        }

        if ($field instanceof Checkbox) {
            return $this->generateCheckbox($field, $randomizer);
        }

        if ($field instanceof Toggle) {
            return $this->generateToggle($field, $randomizer);
        }

        if ($field instanceof TagInput) {
            return $this->generateTags($field, $randomizer);
        }

        if ($field instanceof DatePicker) {
            return $this->generateDate($field, $randomizer, $anchor);
        }

        if ($field instanceof TimePicker) {
            return $this->generateTime($field, $randomizer);
        }

        if ($field instanceof DateTimePicker) {
            return $this->generateDateTime($field, $randomizer, $anchor);
        }

        if ($field instanceof DateRangePicker) {
            return $this->generateDateRange($field, $randomizer, $anchor);
        }

        if ($field instanceof FileUpload) {
            return $this->generateUpload($field, $randomizer);
        }

        return null;
    }

    private function generateText(TextInput $field, Randomizer $randomizer): string
    {
        $rules = $this->extractStringRules($field);
        $inputMask = $field->getInputMask();
        if ($inputMask !== null && $inputMask !== '') {
            return $this->generateFromMask($inputMask, $randomizer);
        }

        if (isset($rules['in']) && is_array($rules['in']) && $rules['in'] !== []) {
            /** @var list<string> $allowed */
            $allowed = $rules['in'];

            return $allowed[$randomizer->getInt(0, count($allowed) - 1)];
        }

        if (isset($rules['uuid'])) {
            return $this->deterministicUuid($randomizer);
        }

        if (isset($rules['ip'])) {
            return '192.0.2.'.$randomizer->getInt(1, 254);
        }

        $minLen = $this->intOrNull($this->readProperty($field, 'minLength'));
        $maxLen = $this->intOrNull($this->readProperty($field, 'maxLength'));

        if (isset($rules['size']) && is_int($rules['size'])) {
            $minLen = $rules['size'];
            $maxLen = $rules['size'];
        } else {
            if (isset($rules['min']) && is_int($rules['min'])) {
                $minLen = max($minLen ?? 0, $rules['min']);
            }
            if (isset($rules['max']) && is_int($rules['max'])) {
                $maxLen = $maxLen !== null ? min($maxLen, $rules['max']) : $rules['max'];
            }
            if (isset($rules['between']) && is_array($rules['between'])) {
                $bMin = $rules['between'][0];
                $bMax = $rules['between'][1];
                $minLen = max($minLen ?? 0, $bMin);
                $maxLen = $maxLen !== null ? min($maxLen, $bMax) : $bMax;
            }
        }

        if (isset($rules['digits']) && is_int($rules['digits'])) {
            return $this->randomChars('0123456789', max(1, $rules['digits']), $randomizer);
        }

        if (isset($rules['digits_between']) && is_array($rules['digits_between'])) {
            $dMin = max(1, $rules['digits_between'][0]);
            $dMax = max($dMin, $rules['digits_between'][1]);

            return $this->randomChars('0123456789', $randomizer->getInt($dMin, $dMax), $randomizer);
        }

        $rawType = $this->readProperty($field, 'type');
        $type = is_string($rawType) ? strtolower($rawType) : 'text';
        $n = $randomizer->getInt(10, 999);

        if ($type === 'email' || isset($rules['email'])) {
            $email = "alex.morgan{$n}@example.com";
            if ($maxLen !== null && strlen($email) > $maxLen) {
                $short = "a{$n}@e.co";

                return strlen($short) <= $maxLen ? $short : substr($short, 0, max(1, $maxLen));
            }

            return $email;
        }

        if ($type === 'url' || isset($rules['url'])) {
            $url = "https://example.com/item-{$n}";
            if ($maxLen !== null && strlen($url) > $maxLen) {
                return substr($url, 0, max(1, $maxLen));
            }

            return $url;
        }

        if ($type === 'tel') {
            $twoDigit = str_pad((string) $randomizer->getInt(0, 99), 2, '0', STR_PAD_LEFT);

            return "+1-555-01{$twoDigit}";
        }

        $prefix = '';
        if (isset($rules['starts_with']) && is_array($rules['starts_with']) && $rules['starts_with'] !== []) {
            /** @var list<string> $starts */
            $starts = $rules['starts_with'];
            $prefix = $starts[0];
        }

        $suffix = '';
        if (isset($rules['ends_with']) && is_array($rules['ends_with']) && $rules['ends_with'] !== []) {
            /** @var list<string> $ends */
            $ends = $rules['ends_with'];
            $suffix = $ends[0];
        }

        $charset = match (true) {
            isset($rules['alpha']) => 'abcdefghijklmnopqrstuvwxyz',
            isset($rules['alpha_num']) => 'abcdefghijklmnopqrstuvwxyz0123456789',
            isset($rules['alpha_dash']) => 'abcdefghijklmnopqrstuvwxyz0123456789_-',
            default => null,
        };

        if ($charset !== null) {
            $targetLen = $this->resolveTargetLength($minLen, $maxLen, 10);
            $middleLen = max(0, $targetLen - strlen($prefix) - strlen($suffix));
            $value = $prefix.$this->randomChars($charset, $middleLen, $randomizer).$suffix;

            return $this->clampLength($value, $minLen, $maxLen, $charset, $randomizer);
        }

        $base = $prefix !== '' || $suffix !== ''
            ? $prefix.'Sample'.$n.$suffix
            : 'Sample text '.$n;

        return $this->clampLength($base, $minLen, $maxLen, 'abcdefghijklmnopqrstuvwxyz', $randomizer);
    }

    private function generatePassword(PasswordInput $field, Randomizer $randomizer): string
    {
        $minLen = $this->intOrNull($this->readProperty($field, 'minLength'));
        $maxLen = $this->intOrNull($this->readProperty($field, 'maxLength'));

        $desired = max(12, $minLen ?? 12);
        $targetLen = $maxLen !== null ? min($desired, max(1, $maxLen)) : $desired;
        if ($minLen !== null && $targetLen < $minLen) {
            $targetLen = $minLen;
        }

        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $symbols = '!#';

        $seedChars = [
            $upper[$randomizer->getInt(0, strlen($upper) - 1)],
            $lower[$randomizer->getInt(0, strlen($lower) - 1)],
            $digits[$randomizer->getInt(0, strlen($digits) - 1)],
            $symbols[$randomizer->getInt(0, strlen($symbols) - 1)],
        ];

        $pool = $upper.$lower.$digits.$symbols;
        while (count($seedChars) < $targetLen) {
            $seedChars[] = $pool[$randomizer->getInt(0, strlen($pool) - 1)];
        }

        $result = implode('', array_slice($seedChars, 0, $targetLen));

        return $result;
    }

    private function generateTextarea(Textarea $field, Randomizer $randomizer): string
    {
        $rules = $this->extractStringRules($field);
        $minLen = $this->intOrNull($this->readProperty($field, 'minLength'));
        $maxLen = $this->intOrNull($this->readProperty($field, 'maxLength'));

        if (isset($rules['min']) && is_int($rules['min'])) {
            $minLen = max($minLen ?? 0, $rules['min']);
        }
        if (isset($rules['max']) && is_int($rules['max'])) {
            $maxLen = $maxLen !== null ? min($maxLen, $rules['max']) : $rules['max'];
        }
        if (isset($rules['size']) && is_int($rules['size'])) {
            $minLen = $rules['size'];
            $maxLen = $rules['size'];
        }

        $sentences = [];
        $wordCount = count(self::WORDS);
        for ($s = 0; $s < 3; $s++) {
            $words = [];
            for ($w = 0; $w < 7; $w++) {
                $words[] = self::WORDS[$randomizer->getInt(0, $wordCount - 1)];
            }
            $sentences[] = ucfirst(implode(' ', $words)).'.';
        }

        $text = implode(' ', $sentences);
        if ($minLen !== null) {
            while (strlen($text) < $minLen) {
                $text .= ' '.ucfirst(self::WORDS[$randomizer->getInt(0, $wordCount - 1)]).' note.';
            }
        }

        if ($maxLen !== null && strlen($text) > $maxLen) {
            $text = rtrim(substr($text, 0, max(0, $maxLen)));
            if ($minLen !== null && strlen($text) < $minLen) {
                $text = str_pad($text, $minLen, 'a');
            }
        }

        return $text;
    }

    private function generateNumber(NumberInput $field, Randomizer $randomizer): int|float
    {
        $rules = $this->extractStringRules($field);
        $isInteger = $this->readProperty($field, 'integer') === true || isset($rules['integer']);
        $rawMin = $this->floatOrNull($this->readProperty($field, 'min'));
        $rawMax = $this->floatOrNull($this->readProperty($field, 'max'));
        $rawStep = $this->readProperty($field, 'step');

        $lo = $rawMin;
        $hi = $rawMax;

        if (isset($rules['min']) && is_numeric($rules['min'])) {
            $val = (float) $rules['min'];
            $lo = $lo !== null ? max($lo, $val) : $val;
        }
        if (isset($rules['gte']) && is_numeric($rules['gte'])) {
            $val = (float) $rules['gte'];
            $lo = $lo !== null ? max($lo, $val) : $val;
        }
        if (isset($rules['gt']) && is_numeric($rules['gt'])) {
            $val = (float) $rules['gt'] + ($isInteger ? 1.0 : 0.01);
            $lo = $lo !== null ? max($lo, $val) : $val;
        }
        if (isset($rules['max']) && is_numeric($rules['max'])) {
            $val = (float) $rules['max'];
            $hi = $hi !== null ? min($hi, $val) : $val;
        }
        if (isset($rules['lte']) && is_numeric($rules['lte'])) {
            $val = (float) $rules['lte'];
            $hi = $hi !== null ? min($hi, $val) : $val;
        }
        if (isset($rules['lt']) && is_numeric($rules['lt'])) {
            $val = (float) $rules['lt'] - ($isInteger ? 1.0 : 0.01);
            $hi = $hi !== null ? min($hi, $val) : $val;
        }
        if (isset($rules['between_numeric']) && is_array($rules['between_numeric'])) {
            $lo = $lo !== null ? max($lo, $rules['between_numeric'][0]) : $rules['between_numeric'][0];
            $hi = $hi !== null ? min($hi, $rules['between_numeric'][1]) : $rules['between_numeric'][1];
        }

        $lo ??= ($hi !== null ? min(0.0, $hi) : 1.0);
        $hi ??= max($lo + 100.0, 100.0);
        if ($hi < $lo) {
            $hi = $lo;
        }

        $step = is_numeric($rawStep) && (float) $rawStep > 0.0 ? (float) $rawStep : null;
        if (isset($rules['multiple_of']) && is_numeric($rules['multiple_of']) && (float) $rules['multiple_of'] > 0.0) {
            $step = (float) $rules['multiple_of'];
        }

        if ($isInteger) {
            $intLo = (int) ceil($lo);
            $intHi = (int) floor($hi);
            if ($intHi < $intLo) {
                $intHi = $intLo;
            }

            if ($step !== null && $step >= 1.0) {
                $intStep = max(1, (int) round($step));
                $firstMultiple = (int) ceil($intLo / $intStep) * $intStep;
                if ($firstMultiple <= $intHi) {
                    $steps = intdiv($intHi - $firstMultiple, $intStep);

                    return $firstMultiple + ($randomizer->getInt(0, $steps) * $intStep);
                }
            }

            return $randomizer->getInt($intLo, $intHi);
        }

        if ($step !== null) {
            $precision = $this->decimalPlaces((string) $step);
            $firstStep = ceil($lo / $step);
            $lastStep = floor($hi / $step);
            if ($lastStep >= $firstStep) {
                $picked = $randomizer->getInt((int) $firstStep, (int) $lastStep);

                return round($picked * $step, $precision);
            }
        }

        $scaledLo = (int) ceil($lo * 100);
        $scaledHi = (int) floor($hi * 100);
        if ($scaledHi < $scaledLo) {
            return round($lo, 2);
        }

        return round($randomizer->getInt($scaledLo, $scaledHi) / 100, 2);
    }

    private function generateCurrency(CurrencyInput $field, Randomizer $randomizer): float
    {
        $rawMin = $this->floatOrNull($this->readProperty($field, 'min'));
        $rawMax = $this->floatOrNull($this->readProperty($field, 'max'));
        $rawPrecision = $this->intOrNull($this->readProperty($field, 'precision'));
        $precision = max(0, min(6, $rawPrecision ?? 2));
        $allowNegative = $this->readProperty($field, 'allowNegative') === true;

        $lo = $rawMin ?? ($allowNegative ? -100.0 : 0.0);
        $hi = $rawMax ?? max($lo + 1000.0, 1000.0);
        if ($hi < $lo) {
            $hi = $lo;
        }

        $factor = 10 ** $precision;
        $scaledLo = (int) ceil($lo * $factor);
        $scaledHi = (int) floor($hi * $factor);
        if ($scaledHi < $scaledLo) {
            return round($lo, $precision);
        }

        return round($randomizer->getInt($scaledLo, $scaledHi) / $factor, $precision);
    }

    private function generateHidden(HiddenInput $field, Randomizer $randomizer): mixed
    {
        if ($field->hasDefault() && $field->getDefault() !== null) {
            $default = $field->getDefault();

            return $default instanceof Closure ? null : $default;
        }

        $rules = $this->extractStringRules($field);
        if (isset($rules['in']) && is_array($rules['in']) && $rules['in'] !== []) {
            /** @var list<string> $allowed */
            $allowed = $rules['in'];

            return $allowed[0];
        }
        if (isset($rules['integer'])) {
            return 1;
        }
        if (isset($rules['numeric'])) {
            return 1.0;
        }
        if (isset($rules['boolean'])) {
            return true;
        }
        if (isset($rules['uuid'])) {
            return $this->deterministicUuid($randomizer);
        }
        if (isset($rules['array'])) {
            return [];
        }

        return 'sample-value';
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function generateSingleOption(
        AbstractOptionField $field,
        string $fieldPath,
        ?string $formId,
        array $state,
        ?Request $request,
        Randomizer $randomizer,
        bool $includeRemoteSamples,
    ): string|int|null {
        $pool = $this->resolveOptionPool($field, $fieldPath, $formId, $state, $request, $includeRemoteSamples);
        if ($pool === []) {
            return null;
        }

        return $pool[$randomizer->getInt(0, count($pool) - 1)];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<string|int>
     */
    private function generateMultiOption(
        MultiSelect|CheckboxGroup $field,
        string $fieldPath,
        ?string $formId,
        array $state,
        ?Request $request,
        Randomizer $randomizer,
        bool $includeRemoteSamples,
    ): array {
        $pool = $this->resolveOptionPool($field, $fieldPath, $formId, $state, $request, $includeRemoteSamples);
        if ($pool === []) {
            return [];
        }

        $minItems = $this->intOrNull($this->readProperty($field, 'minItems'));
        $maxItems = $this->intOrNull($this->readProperty($field, 'maxItems'));

        if ($maxItems === 0) {
            return [];
        }

        $poolSize = count($pool);
        $lo = min($poolSize, max(0, $minItems ?? 1));
        $hi = min($poolSize, max($lo, $maxItems ?? 2));
        $count = $randomizer->getInt($lo, $hi);

        if ($count === 0) {
            return [];
        }

        $keys = $randomizer->pickArrayKeys($pool, $count);
        $picked = [];
        foreach ($keys as $key) {
            $picked[] = $pool[$key];
        }

        return $picked;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function generateCombobox(
        Combobox $field,
        string $fieldPath,
        ?string $formId,
        array $state,
        ?Request $request,
        Randomizer $randomizer,
        bool $includeRemoteSamples,
    ): mixed {
        $pool = $this->resolveOptionPool($field, $fieldPath, $formId, $state, $request, $includeRemoteSamples);

        if ($field->isMultiple()) {
            if ($pool === []) {
                return $field->allowsCustom() ? ['Sample Option'] : [];
            }

            $count = $randomizer->getInt(1, min(2, count($pool)));
            $keys = $randomizer->pickArrayKeys($pool, $count);
            $picked = [];
            foreach ($keys as $key) {
                $picked[] = $pool[$key];
            }

            return $picked;
        }

        if ($pool === []) {
            return $field->allowsCustom() ? 'Sample Option' : null;
        }

        return $pool[$randomizer->getInt(0, count($pool) - 1)];
    }

    private function generateCheckbox(Checkbox $field, Randomizer $randomizer): mixed
    {
        $checkedValue = $this->readProperty($field, 'checkedValue');
        $uncheckedValue = $this->readProperty($field, 'uncheckedValue');
        $rules = $this->extractStringRules($field);

        if ($this->readProperty($field, 'required') === true || isset($rules['accepted']) || isset($rules['required'])) {
            return $checkedValue;
        }

        return $randomizer->getInt(0, 1) === 1 ? $checkedValue : $uncheckedValue;
    }

    private function generateToggle(Toggle $field, Randomizer $randomizer): bool
    {
        $rules = $this->extractStringRules($field);
        if ($this->readProperty($field, 'required') === true || isset($rules['accepted']) || isset($rules['required'])) {
            return true;
        }

        return $randomizer->getInt(0, 1) === 1;
    }

    /**
     * @return list<string>
     */
    private function generateTags(TagInput $field, Randomizer $randomizer): array
    {
        $minTags = $this->intOrNull($this->readProperty($field, 'minTags'));
        $maxTags = $this->intOrNull($this->readProperty($field, 'maxTags'));
        $allowCustom = $this->readProperty($field, 'allowCustom') === true;

        if ($maxTags === 0) {
            return [];
        }

        $pool = [];
        foreach ($field->getOptions() as $item) {
            if (! $item->disabled) {
                $pool[] = (string) $item->value;
            }
        }

        if ($pool === [] && $allowCustom) {
            $pool = ['alpha', 'beta', 'gamma', 'delta', 'epsilon'];
        }

        if ($pool === []) {
            return [];
        }

        $poolSize = count($pool);
        $lo = min($poolSize, max(0, $minTags ?? 1));
        $hi = min($poolSize, max($lo, $maxTags ?? 3));
        $count = $randomizer->getInt($lo, $hi);

        if ($count === 0) {
            return [];
        }

        $keys = $randomizer->pickArrayKeys($pool, $count);
        $tags = [];
        foreach ($keys as $key) {
            $tags[] = $pool[$key];
        }

        return $tags;
    }

    private function generateDate(DatePicker $field, Randomizer $randomizer, CarbonImmutable $anchor): string
    {
        $rawMin = $this->stringOrNull($this->readProperty($field, 'minDate'));
        $rawMax = $this->stringOrNull($this->readProperty($field, 'maxDate'));
        $rawDisabled = $this->readProperty($field, 'disabledDates');

        $disabled = [];
        if (is_array($rawDisabled)) {
            foreach ($rawDisabled as $entry) {
                if (is_string($entry) && $entry !== '') {
                    $disabled[$this->normalizeDateKey($entry)] = true;
                }
            }
        }

        $start = $rawMin !== null ? $this->parseDate($rawMin, $anchor->getTimezone()->getName()) : null;
        $end = $rawMax !== null ? $this->parseDate($rawMax, $anchor->getTimezone()->getName()) : null;

        $start ??= ($end !== null ? $end->subDays(30) : $anchor->subDays(30));
        $end ??= $start->addDays(60);
        if ($end->lt($start)) {
            $end = $start;
        }

        $totalDays = (int) $start->diffInDays($end);
        $chosen = $start;

        if ($totalDays > 0) {
            $found = false;
            for ($attempt = 0; $attempt < 64; $attempt++) {
                $candidate = $start->addDays($randomizer->getInt(0, $totalDays));
                if (! isset($disabled[$candidate->toDateString()])) {
                    $chosen = $candidate;
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                for ($offset = 0; $offset <= min($totalDays, 366); $offset++) {
                    $candidate = $start->addDays($offset);
                    if (! isset($disabled[$candidate->toDateString()])) {
                        $chosen = $candidate;

                        break;
                    }
                }
            }
        }

        return $chosen->format($field->getFormat());
    }

    private function generateTime(TimePicker $field, Randomizer $randomizer): string
    {
        $rawMin = $this->stringOrNull($this->readProperty($field, 'minTime'));
        $rawMax = $this->stringOrNull($this->readProperty($field, 'maxTime'));
        $rawStep = $this->intOrNull($this->readProperty($field, 'step'));
        $step = max(1, $rawStep ?? 60);
        $format = $this->stringOrNull($this->readProperty($field, 'format')) ?? 'H:i';

        $lo = $rawMin !== null ? $this->parseTimeSeconds($rawMin) : 0;
        $hi = $rawMax !== null ? $this->parseTimeSeconds($rawMax) : 86399;
        if ($hi < $lo) {
            $hi = $lo;
        }

        $firstSlot = (int) ceil($lo / $step) * $step;
        $lastSlot = (int) floor($hi / $step) * $step;

        if ($lastSlot >= $firstSlot) {
            $slots = intdiv($lastSlot - $firstSlot, $step);
            $seconds = $firstSlot + ($randomizer->getInt(0, $slots) * $step);
        } else {
            $seconds = $lo;
        }

        $seconds = max(0, min(86399, $seconds));
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        return CarbonImmutable::createFromTime($hours, $minutes, $secs, 'UTC')->format($format);
    }

    private function generateDateTime(DateTimePicker $field, Randomizer $randomizer, CarbonImmutable $anchor): string
    {
        $rawMin = $this->stringOrNull($this->readProperty($field, 'minDateTime'));
        $rawMax = $this->stringOrNull($this->readProperty($field, 'maxDateTime'));
        $rawStep = $this->intOrNull($this->readProperty($field, 'step'));
        $step = max(1, $rawStep ?? 60);
        $tzName = $anchor->getTimezone()->getName();

        $start = $rawMin !== null ? $this->parseDate($rawMin, $tzName) : null;
        $end = $rawMax !== null ? $this->parseDate($rawMax, $tzName) : null;

        $start ??= ($end !== null ? $end->subDays(7) : $anchor->subDays(7));
        $end ??= $start->addDays(14);
        if ($end->lt($start)) {
            $end = $start;
        }

        $loTs = $start->getTimestamp();
        $hiTs = $end->getTimestamp();
        $firstSlot = (int) ceil($loTs / $step) * $step;
        $lastSlot = (int) floor($hiTs / $step) * $step;

        $pickedTs = $lastSlot >= $firstSlot
            ? $firstSlot + ($randomizer->getInt(0, intdiv($lastSlot - $firstSlot, $step)) * $step)
            : $loTs;

        return CarbonImmutable::createFromTimestamp($pickedTs, $tzName)->format($field->getFormat());
    }

    /**
     * @return array{start: string, end: string}
     */
    private function generateDateRange(DateRangePicker $field, Randomizer $randomizer, CarbonImmutable $anchor): array
    {
        $rawMin = $this->stringOrNull($this->readProperty($field, 'minDate'));
        $rawMax = $this->stringOrNull($this->readProperty($field, 'maxDate'));
        $maxSpanDays = $field->getMaxSpanDays();
        $allowedSpan = min(7, $maxSpanDays ?? 7);
        $tzName = $anchor->getTimezone()->getName();

        $boundStart = $rawMin !== null ? $this->parseDate($rawMin, $tzName) : null;
        $boundEnd = $rawMax !== null ? $this->parseDate($rawMax, $tzName) : null;

        $boundStart ??= ($boundEnd !== null ? $boundEnd->subDays(30) : $anchor->subDays(14));
        $boundEnd ??= $boundStart->addDays(30);
        if ($boundEnd->lt($boundStart)) {
            $boundEnd = $boundStart;
        }

        $totalDays = (int) $boundStart->diffInDays($boundEnd);
        $startOffset = $totalDays > 0 ? $randomizer->getInt(0, $totalDays) : 0;
        $start = $boundStart->addDays($startOffset);

        $remainingDays = max(0, (int) $start->diffInDays($boundEnd));
        $spanUpper = min($allowedSpan, $remainingDays);
        $span = $spanUpper > 0 ? $randomizer->getInt(0, $spanUpper) : 0;
        $end = $start->addDays($span);

        $format = $field->getFormat();

        return [
            'start' => $start->format($format),
            'end' => $end->format($format),
        ];
    }

    private function generateUpload(FileUpload $field, Randomizer $randomizer): mixed
    {
        $rules = $this->extractStringRules($field);
        $isRequired = $this->readProperty($field, 'required') === true || isset($rules['required']);

        if (! $isRequired) {
            return $field->isMultiple() ? [] : null;
        }

        $isImage = $field instanceof ImageUpload;
        $payload = [
            'token' => 'tmp_'.$this->deterministicUuid($randomizer),
            'name' => $isImage ? 'sample.png' : 'sample.pdf',
            'size' => 1024,
            'mime' => $isImage ? 'image/png' : 'application/pdf',
        ];

        return $field->isMultiple() ? [$payload] : $payload;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<string|int>
     */
    private function resolveOptionPool(
        AbstractOptionField $field,
        string $fieldPath,
        ?string $formId,
        array $state,
        ?Request $request,
        bool $includeRemoteSamples,
    ): array {
        $pool = [];
        foreach ($field->getOptions() as $item) {
            if (! $item->disabled) {
                $pool[] = $item->value;
            }
        }

        if ($pool !== []) {
            return $pool;
        }

        if (! $includeRemoteSamples) {
            return [];
        }

        $providerSpec = $field->getOptionProvider();
        if ($providerSpec === null) {
            return [];
        }

        try {
            $container = $this->container ?? IlluminateContainer::getInstance();
            $provider = $providerSpec instanceof OptionProviderContract
                ? $providerSpec
                : $container->make($providerSpec);

            if (! $provider instanceof OptionProviderContract) {
                return [];
            }

            $tenantId = null;
            if ($container->bound(TenantContext::class)) {
                $tenantId = $container->make(TenantContext::class)->resolve($request, enforceStrict: false);
            }

            $user = $request?->user();
            $optionContext = new OptionContext(
                formId: $formId,
                fieldPath: $fieldPath,
                ownerKey: null,
                subjectId: null,
                dependencies: $state,
                tenantId: $tenantId,
                user: $user instanceof Authenticatable ? $user : null,
                meta: [],
            );

            $collection = $provider->search(new OptionQuery(
                search: '',
                page: 1,
                perPage: 10,
                dependencies: $state,
                selected: [],
                context: $optionContext,
            ));

            foreach ($collection->items as $item) {
                if (! $item->disabled) {
                    $pool[] = $item->value;
                }
            }
        } catch (Throwable) {
            return [];
        }

        return $pool;
    }

    /**
     * @param  list<array{path: string, field: AbstractField}>  $activeFields
     * @param  array<string, mixed>  $state
     * @param  array<string, true>  $lockedPaths
     */
    private function syncConfirmedAndSameRules(array $activeFields, array &$state, array $lockedPaths): void
    {
        foreach ($activeFields as $entry) {
            $path = $entry['path'];
            $rules = $this->extractStringRules($entry['field']);

            if (isset($rules['confirmed'])) {
                $confirmPath = $path.'_confirmation';
                if (! isset($lockedPaths[$confirmPath]) && PathResolver::exists($state, $path)) {
                    PathResolver::set($state, $confirmPath, PathResolver::get($state, $path));
                }
            }

            if (isset($rules['same']) && is_string($rules['same']) && $rules['same'] !== '') {
                $otherPath = $rules['same'];
                if (PathResolver::exists($state, $otherPath) && ! isset($lockedPaths[$path])) {
                    PathResolver::set($state, $path, PathResolver::get($state, $otherPath));
                } elseif (PathResolver::exists($state, $path) && ! isset($lockedPaths[$otherPath])) {
                    PathResolver::set($state, $otherPath, PathResolver::get($state, $path));
                }
            }
        }
    }

    private function generateFromMask(string $mask, Randomizer $randomizer): string
    {
        $digits = '0123456789';
        $upper = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $lower = 'abcdefghijklmnopqrstuvwxyz';
        $alnum = $upper.$lower.$digits;
        $output = '';
        $length = strlen($mask);

        for ($i = 0; $i < $length; $i++) {
            $ch = $mask[$i];
            $output .= match ($ch) {
                '9', '#' => $digits[$randomizer->getInt(0, 9)],
                'A' => $upper[$randomizer->getInt(0, 25)],
                'a' => $lower[$randomizer->getInt(0, 25)],
                '*' => $alnum[$randomizer->getInt(0, 61)],
                default => $ch,
            };
        }

        return $output;
    }

    private function deterministicUuid(Randomizer $randomizer): string
    {
        $bytes = $randomizer->getBytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function extractStringRules(AbstractField $field): array
    {
        $rawRules = $this->readProperty($field, 'rules');
        $parsed = [];

        if (! is_array($rawRules)) {
            return $parsed;
        }

        foreach ($rawRules as $rule) {
            if (! is_string($rule)) {
                continue;
            }

            $parts = explode(':', $rule, 2);
            $name = strtolower(trim($parts[0]));
            $param = $parts[1] ?? '';

            match ($name) {
                'required', 'confirmed', 'accepted', 'email', 'url', 'uuid', 'ip', 'integer', 'numeric', 'boolean', 'array', 'alpha', 'alpha_num', 'alpha_dash' => $parsed[$name] = true,
                'same' => $parsed['same'] = trim($param),
                'in' => $parsed['in'] = array_values(array_filter(array_map('trim', explode(',', $param)), static fn (string $v): bool => $v !== '')),
                'starts_with' => $parsed['starts_with'] = array_values(array_filter(array_map('trim', explode(',', $param)), static fn (string $v): bool => $v !== '')),
                'ends_with' => $parsed['ends_with'] = array_values(array_filter(array_map('trim', explode(',', $param)), static fn (string $v): bool => $v !== '')),
                'min', 'max', 'size', 'digits', 'gt', 'gte', 'lt', 'lte', 'multiple_of' => $parsed[$name] = is_numeric($param) ? (str_contains($param, '.') ? (float) $param : (int) $param) : null,
                'digits_between' => $this->storeIntPair($parsed, 'digits_between', $param),
                'between' => $this->storeBetween($parsed, $param),
                default => null,
            };
        }

        return $parsed;
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function storeIntPair(array &$parsed, string $key, string $param): void
    {
        $bounds = array_map('trim', explode(',', $param));
        if (count($bounds) === 2 && is_numeric($bounds[0]) && is_numeric($bounds[1])) {
            $parsed[$key] = [(int) $bounds[0], (int) $bounds[1]];
        }
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function storeBetween(array &$parsed, string $param): void
    {
        $bounds = array_map('trim', explode(',', $param));
        if (count($bounds) === 2 && is_numeric($bounds[0]) && is_numeric($bounds[1])) {
            $parsed['between'] = [(int) $bounds[0], (int) $bounds[1]];
            $parsed['between_numeric'] = [(float) $bounds[0], (float) $bounds[1]];
        }
    }

    private function randomChars(string $charset, int $length, Randomizer $randomizer): string
    {
        if ($length <= 0) {
            return '';
        }

        $max = strlen($charset) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $charset[$randomizer->getInt(0, $max)];
        }

        return $out;
    }

    private function resolveTargetLength(?int $minLen, ?int $maxLen, int $default): int
    {
        $target = $default;
        if ($minLen !== null && $target < $minLen) {
            $target = $minLen;
        }
        if ($maxLen !== null && $target > $maxLen) {
            $target = $maxLen;
        }

        return max(0, $target);
    }

    private function clampLength(
        string $value,
        ?int $minLen,
        ?int $maxLen,
        string $padCharset,
        Randomizer $randomizer,
    ): string {
        if ($maxLen !== null && strlen($value) > $maxLen) {
            $value = substr($value, 0, max(0, $maxLen));
        }

        if ($minLen !== null && strlen($value) < $minLen) {
            $value .= $this->randomChars($padCharset, $minLen - strlen($value), $randomizer);
        }

        return $value;
    }

    private function resolveCount(?int $minItems, ?int $maxItems, bool $allowZeroDefault): int
    {
        if ($maxItems === 0) {
            return 0;
        }

        if ($allowZeroDefault && ($minItems === null || $minItems === 0)) {
            return 0;
        }

        $lower = $minItems ?? 0;
        $desired = max(1, $minItems ?? 1);
        $upper = $maxItems ?? max(2, $desired);

        return max($lower, min($desired, $upper));
    }

    private function parseDate(string $value, string $timezone): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($value, $timezone);
        } catch (Throwable) {
            return null;
        }
    }

    private function normalizeDateKey(string $value): string
    {
        $parsed = $this->parseDate($value, 'UTC');

        return $parsed !== null ? $parsed->toDateString() : $value;
    }

    private function parseTimeSeconds(string $time): int
    {
        $parts = explode(':', trim($time));
        $hours = is_numeric($parts[0]) ? max(0, min(23, (int) $parts[0])) : 0;
        $minutes = isset($parts[1]) && is_numeric($parts[1]) ? max(0, min(59, (int) $parts[1])) : 0;
        $seconds = isset($parts[2]) && is_numeric($parts[2]) ? max(0, min(59, (int) $parts[2])) : 0;

        return ($hours * 3600) + ($minutes * 60) + $seconds;
    }

    private function decimalPlaces(string $number): int
    {
        if (stripos($number, 'e') !== false && is_numeric($number)) {
            $number = rtrim(sprintf('%.10F', (float) $number), '0');
            $number = rtrim($number, '.');
        }

        $dot = strpos($number, '.');

        return $dot === false ? 0 : strlen($number) - $dot - 1;
    }

    /**
     * @param  array<string, true>  $lockedPaths
     * @return array<string, true>
     */
    private function extractRowLockedPaths(array $lockedPaths, string $rowPrefix): array
    {
        $prefixWithDot = $rowPrefix.'.';
        $prefixLen = strlen($prefixWithDot);
        $rowLocked = [];

        foreach (array_keys($lockedPaths) as $lockedPath) {
            if (str_starts_with($lockedPath, $prefixWithDot)) {
                $rowLocked[substr($lockedPath, $prefixLen)] = true;
            }
        }

        return $rowLocked;
    }

    /**
     * @param  array<string, mixed>  $rootState
     * @param  array<string, mixed>  $currentScopeState
     */
    private function setScopedValue(
        array &$rootState,
        array &$currentScopeState,
        string $path,
        mixed $value,
        bool $inRepeater,
    ): void {
        if ($inRepeater) {
            PathResolver::set($currentScopeState, $path, $value);

            return;
        }

        PathResolver::set($rootState, $path, $value);
    }

    /**
     * @param  array<string, true>  $lockedPaths
     * @param  array<string, mixed>  $rootState
     * @param  array<string, mixed>  $currentScopeState
     */
    private function isPathLocked(
        string $path,
        array $lockedPaths,
        array $rootState,
        array $currentScopeState,
        bool $inRepeater,
    ): bool {
        if (isset($lockedPaths[$path])) {
            return true;
        }

        return $inRepeater
            ? PathResolver::exists($currentScopeState, $path)
            : PathResolver::exists($rootState, $path);
    }

    private function relativeRowPath(string $fullPrefix, string $fieldName, string $fullPath): string
    {
        if (preg_match('/^(?:.+\.\d+)(?:\.(.+))?\z/', $fullPrefix, $matches) === 1) {
            $groupSuffix = $matches[1] ?? '';

            return $groupSuffix !== '' ? "{$groupSuffix}.{$fieldName}" : $fieldName;
        }

        return $fullPath;
    }

    private function joinPath(string $prefix, string $name): string
    {
        if ($prefix === '') {
            return $name;
        }

        if ($name === '') {
            return $prefix;
        }

        return "{$prefix}.{$name}";
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    private function floatOrNull(mixed $value): ?float
    {
        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function readProperty(object $object, string $property): mixed
    {
        $reflection = new ReflectionObject($object);

        while (true) {
            if ($reflection->hasProperty($property)) {
                return $reflection->getProperty($property)->getValue($object);
            }

            $parent = $reflection->getParentClass();
            if ($parent === false) {
                return null;
            }

            $reflection = new ReflectionClass($parent->getName());
        }
    }
}
