<?php

declare(strict_types=1);

namespace Eidos\Forms\I18n;

use Eidos\Forms\Contracts\TranslationStoreContract;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormTranslation;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\SchemaHasher;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

final class TranslationOverlayBuilder
{
    private ?bool $hasTranslationsTable = null;

    public function __construct(
        private readonly ?TranslationStoreManager $storeManager = null,
        private readonly ?SchemaSerializer $serializer = null,
        private readonly ?Container $container = null,
    ) {}

    /**
     * Resolve available locales for the form (form config override -> global config -> app locale).
     *
     * @return list<string>
     */
    public function availableLocales(AbstractForm $form): array
    {
        $config = $form->getConfig();
        $raw = $this->readAvailableFromConfig($config);

        if ($raw === []) {
            $container = $this->resolveContainer();
            if ($container->bound('config')) {
                $configured = $container->make('config')->get('form-builder.i18n.available', []);
                if (is_array($configured)) {
                    foreach ($configured as $entry) {
                        if (is_string($entry) && trim($entry) !== '') {
                            $raw[] = trim($entry);
                        }
                    }
                }
            }
        }

        if ($raw === []) {
            $container = $this->resolveContainer();
            $fallback = $container->bound('translator') ? $container->make('translator')->getLocale() : 'en';
            $raw = [$fallback !== '' ? $fallback : 'en'];
        }

        $validated = [];
        foreach ($raw as $locale) {
            try {
                $validated[] = LangFilesTranslationStore::assertValidLocale($locale);
            } catch (\InvalidArgumentException) {
                continue;
            }
        }

        return array_values(array_unique($validated));
    }

    public function isLocaleAvailable(AbstractForm $form, string $locale): bool
    {
        try {
            $safeLocale = LangFilesTranslationStore::assertValidLocale($locale);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return in_array($safeLocale, $this->availableLocales($form), true);
    }

    public function isRtl(string $locale): bool
    {
        $base = strtolower(explode('-', $locale)[0]);
        $rtl = ['ar', 'he', 'fa', 'ur'];
        $container = $this->resolveContainer();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.i18n.rtl_locales', $rtl);
            if (is_array($configured)) {
                $rtl = array_values(array_filter(array_map(
                    static fn (mixed $v): string => is_string($v) ? strtolower(trim($v)) : '',
                    $configured,
                )));
            }
        }

        return in_array($base, $rtl, true) || in_array(strtolower($locale), $rtl, true);
    }

    /**
     * Build the overlay payload for `GET /{formKey}/i18n/{locale}`.
     * Resolution order: tenant DB override -> store for locale -> explicit label -> source locale fallback.
     *
     * @return array{
     *     locale: string,
     *     dir: 'ltr'|'rtl',
     *     structureHash: string,
     *     strings: array<string, array<string, string>>,
     *     options: array<string, list<array{value: string|int, label: string}>>,
     *     messages: array<string, string>,
     *     dateFormat: array{locale: string, dir: 'ltr'|'rtl'},
     * }
     */
    public function build(
        AbstractForm $form,
        string $locale,
        int|string|null $tenantId = null,
        ?Request $request = null,
    ): array {
        $safeLocale = LangFilesTranslationStore::assertValidLocale($locale);
        $container = $this->resolveContainer();
        $serializer = $this->serializer ?? ($container->bound(SchemaSerializer::class) ? $container->make(SchemaSerializer::class) : new SchemaSerializer($container));

        $translator = $container->bound('translator') ? $container->make('translator') : null;
        $previousLocale = $translator?->getLocale();
        $translator?->setLocale($safeLocale);

        try {
            $effective = $serializer->resolveEffectiveSchema(
                form: $form,
                request: $request,
                context: [
                    'user' => $request?->user(),
                    'record' => $form->getRecord(),
                    'form' => $form,
                    'request' => $request,
                ],
                tenantId: $tenantId,
                resolveTenant: false,
            );

            $serializedNodes = [];
            foreach ($effective['nodes'] as $node) {
                $serializedNodes[] = $node->toArray([
                    'user' => $request?->user(),
                    'record' => $form->getRecord(),
                    'form' => $form,
                    'request' => $request,
                ]);
            }

            $structureHash = SchemaHasher::hashStructure($serializedNodes);
            $mergedEntries = $this->loadMergedEntries($form->id(), $safeLocale, $tenantId);

            $strings = [];
            $options = [];
            $formPrefix = "forms.{$form->id()}.";

            foreach ($mergedEntries as $fullKey => $value) {
                if (! str_starts_with($fullKey, $formPrefix)) {
                    continue;
                }

                $relative = substr($fullKey, strlen($formPrefix));

                if (preg_match('/\Afields\.(.+)\.options\.([^.]+)\z/', $relative, $optMatches) === 1) {
                    $fieldPath = $optMatches[1];
                    $optValue = $optMatches[2];
                    $options[$fieldPath][] = [
                        'value' => ctype_digit($optValue) ? (int) $optValue : $optValue,
                        'label' => $value,
                    ];

                    continue;
                }

                if (preg_match('/\A(fields|containers|actions|display)\.(.+)\.([^.]+)\z/', $relative, $strMatches) === 1) {
                    $nodeKey = "{$strMatches[1]}.{$strMatches[2]}";
                    $attr = $strMatches[3];
                    $strings[$nodeKey][$attr] = $value;
                }
            }

            // Fill remaining explicit static labels/options from schema extraction as source fallback.
            $extracted = (new TranslationExtractor)->extract($form);
            foreach ($extracted as $fullKey => $meta) {
                if (isset($mergedEntries[$fullKey])) {
                    continue;
                }

                $relative = substr($fullKey, strlen($formPrefix));
                if (preg_match('/\Afields\.(.+)\.options\.([^.]+)\z/', $relative, $optMatches) === 1) {
                    $fieldPath = $optMatches[1];
                    $optValue = $optMatches[2];
                    $options[$fieldPath][] = [
                        'value' => ctype_digit($optValue) ? (int) $optValue : $optValue,
                        'label' => $meta['source'],
                    ];

                    continue;
                }

                if (preg_match('/\A(fields|containers|actions|display)\.(.+)\.([^.]+)\z/', $relative, $strMatches) === 1) {
                    $nodeKey = "{$strMatches[1]}.{$strMatches[2]}";
                    $attr = $strMatches[3];
                    $strings[$nodeKey][$attr] = $meta['source'];
                }
            }

            $dir = $this->isRtl($safeLocale) ? 'rtl' : 'ltr';

            return [
                'locale' => $safeLocale,
                'dir' => $dir,
                'structureHash' => $structureHash,
                'strings' => $strings,
                'options' => $options,
                'messages' => $this->loadPackageUiMessages($safeLocale),
                'dateFormat' => [
                    'locale' => $safeLocale,
                    'dir' => $dir,
                ],
            ];
        } finally {
            if ($translator !== null && $previousLocale !== null) {
                $translator->setLocale($previousLocale);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function loadMergedEntries(string $formKey, string $locale, int|string|null $tenantId): array
    {
        $entries = [];
        $langStore = new LangFilesTranslationStore($this->resolveContainer());
        $entries += $langStore->load($formKey, $locale, $tenantId);

        $activeStore = $this->resolveStore();
        if (! $activeStore instanceof LangFilesTranslationStore) {
            $entries = [...$entries, ...$activeStore->load($formKey, $locale, $tenantId)];
        }

        // Database tenant overrides take top precedence only when i18n store is not restricted to lang_files.
        $container = $this->resolveContainer();
        $storeDriver = $container->bound('config')
            ? $container->make('config')->get('form-builder.i18n.store', 'lang_files')
            : 'lang_files';
        $normalizedStore = is_string($storeDriver) ? strtolower(trim($storeDriver)) : 'lang_files';

        if (
            $normalizedStore !== 'lang_files'
            && ! $activeStore instanceof DatabaseTranslationStore
            && $this->hasTranslationsTable()
        ) {
            $dbStore = new DatabaseTranslationStore;
            $dbEntries = $dbStore->load($formKey, $locale, $tenantId);
            if ($dbEntries !== []) {
                $entries = [...$entries, ...$dbEntries];
            }
        }

        return $entries;
    }

    private function hasTranslationsTable(): bool
    {
        if ($this->hasTranslationsTable !== null) {
            return $this->hasTranslationsTable;
        }

        return $this->hasTranslationsTable = Schema::hasTable(FormTranslation::configuredTable());
    }

    /**
     * @return array<string, string>
     */
    private function loadPackageUiMessages(string $locale): array
    {
        if (! function_exists('trans')) {
            return [];
        }

        $group = trans('form-builder::form-builder', [], $locale);
        if (! is_array($group)) {
            return [];
        }

        return $this->flattenStrings($group);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, string>
     */
    private function flattenStrings(array $data, string $prefix = ''): array
    {
        $flat = [];
        foreach ($data as $key => $value) {
            $full = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
            if (is_array($value)) {
                $flat += $this->flattenStrings($value, $full);
            } elseif (is_string($value)) {
                $flat[$full] = $value;
            }
        }

        return $flat;
    }

    private function resolveStore(): TranslationStoreContract
    {
        $container = $this->resolveContainer();
        if ($this->storeManager !== null) {
            /** @var TranslationStoreContract $driver */
            $driver = $this->storeManager->driver();

            return $driver;
        }

        if ($container->bound(TranslationStoreContract::class)) {
            return $container->make(TranslationStoreContract::class);
        }

        if ($container->bound(TranslationStoreManager::class)) {
            /** @var TranslationStoreContract $driver */
            $driver = $container->make(TranslationStoreManager::class)->driver();

            return $driver;
        }

        return new LangFilesTranslationStore($container);
    }

    /**
     * @return list<string>
     */
    private function readAvailableFromConfig(object $config): array
    {
        if (! method_exists($config, 'getAvailableLocales')) {
            return [];
        }

        $raw = $config->getAvailableLocales();
        if (! is_array($raw)) {
            return [];
        }

        $list = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $list[] = trim($entry);
            }
        }

        return $list;
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
