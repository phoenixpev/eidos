import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, nextTick, type PropType } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    FORM_BUILDER_PLUGIN_KEY,
    createFormBuilderContext,
    createMergedRegistry,
    createRegistry,
    type FieldSchema,
} from '@/index';
import {
    FormAddressSearch as BarrelFormAddressSearch,
    FormAudioRecorder as BarrelFormAudioRecorder,
    FormCameraCapture as BarrelFormCameraCapture,
    FormCodeEditor as BarrelFormCodeEditor,
    FormImageAnnotator as BarrelFormImageAnnotator,
    FormLocationPicker as BarrelFormLocationPicker,
    FormPaymentField as BarrelFormPaymentField,
    FormPhoneInput as BarrelFormPhoneInput,
    FormRecurrenceField as BarrelFormRecurrenceField,
    FormVideoRecorder as BarrelFormVideoRecorder,
    ImageCropModal as BarrelCropModal,
    LeafletMapAdapter as BarrelLeafletMapAdapter,
    MapLibreMapAdapter as BarrelMapLibreMapAdapter,
    MarkdownEditorField as BarrelMarkdownField,
    MatrixField as BarrelMatrixField,
    RichTextField as BarrelRichTextField,
    SignatureField as BarrelSignatureField,
    SliderField as BarrelSliderField,
    addressPluginComponents as barrelAddressPluginComponents,
    annotatorPluginComponents as barrelAnnotatorPluginComponents,
    codeEditorPluginComponents as barrelCodeEditorPluginComponents,
    createPluginFields,
    createS3MultipartClient as barrelCreateS3MultipartClient,
    createTusClient as barrelCreateTusClient,
    createUploadIndexedDbStore as barrelCreateUploadIndexedDbStore,
    expandOccurrences as barrelExpandOccurrences,
    formatMinorAmount as barrelFormatMinorAmount,
    generateAddressSessionToken as barrelGenerateAddressSessionToken,
    getMapAdapter as barrelGetMapAdapter,
    getUtf8ByteLength as barrelGetUtf8ByteLength,
    lintJsonSource as barrelLintJsonSource,
    localEndOfDayToUtcUntil as barrelLocalEndOfDayToUtcUntil,
    locationPluginComponents as barrelLocationPluginComponents,
    mediaCapturePluginComponents as barrelMediaCapturePluginComponents,
    parseICalendar as barrelParseICalendar,
    parseRrule as barrelParseRrule,
    paymentPluginComponents as barrelPaymentPluginComponents,
    phonePluginComponents as barrelPhonePluginComponents,
    pluginFieldComponents,
    recurrencePluginComponents as barrelRecurrencePluginComponents,
    registerMapAdapter as barrelRegisterMapAdapter,
    resolveMapAdapterFromRegistry as barrelResolveMapAdapterFromRegistry,
    resumablePluginHelpers as barrelResumablePluginHelpers,
    serializeRrule as barrelSerializeRrule,
    summarizeRecurrence as barrelSummarizeRecurrence,
    toICalendar as barrelToICalendar,
    useAddressLookup as barrelUseAddressLookup,
    useCodeEditor as barrelUseCodeEditor,
    useImageAnnotator as barrelUseImageAnnotator,
    useLocationPicker as barrelUseLocationPicker,
    useMediaCapture as barrelUseMediaCapture,
    useMediaRecorder as barrelUseMediaRecorder,
    usePaymentField as barrelUsePaymentField,
    usePhoneInput as barrelUsePhoneInput,
    useRecurrence as barrelUseRecurrence,
    useResumableUpload as barrelUseResumableUpload,
    validateRecurrenceRule as barrelValidateRecurrenceRule,
} from '@/plugins';
import {
    FormAddressSearch,
    addressPluginComponents,
    generateAddressSessionToken,
    useAddressLookup,
} from '@/plugins/address';
import {
    FormImageAnnotator,
    annotatorPluginComponents,
    useImageAnnotator,
} from '@/plugins/annotator';
import {
    FormCodeEditor,
    codeEditorPluginComponents,
    getUtf8ByteLength,
    lintJsonSource,
    useCodeEditor,
} from '@/plugins/code-editor';
import { ImageCropModal, cropperPluginComponents } from '@/plugins/cropper';
import { inputPluginComponents } from '@/plugins/inputs';
import {
    FormLocationPicker,
    LeafletMapAdapter,
    MapLibreMapAdapter,
    getMapAdapter,
    locationPluginComponents,
    registerMapAdapter,
    resolveMapAdapterFromRegistry,
    useLocationPicker,
} from '@/plugins/location';
import { MarkdownEditorField } from '@/plugins/markdown';
import { matrixPluginComponents } from '@/plugins/matrix';
import {
    FormAudioRecorder,
    FormCameraCapture,
    FormVideoRecorder,
    mediaCapturePluginComponents,
    useMediaCapture,
    useMediaRecorder,
} from '@/plugins/media-capture';
import {
    FormPaymentField,
    formatMinorAmount,
    paymentPluginComponents,
    usePaymentField,
} from '@/plugins/payment-stripe';
import {
    FormPhoneInput,
    phonePluginComponents,
    usePhoneInput,
} from '@/plugins/phone';
import {
    FormRecurrenceField,
    expandOccurrences,
    localEndOfDayToUtcUntil,
    parseICalendar,
    parseRrule,
    recurrencePluginComponents,
    serializeRrule,
    summarizeRecurrence,
    toICalendar,
    useRecurrence,
    validateRecurrenceRule,
} from '@/plugins/recurrence';
import {
    createS3MultipartClient,
    createTusClient,
    createUploadIndexedDbStore,
    resumablePluginHelpers,
    useResumableUpload,
} from '@/plugins/resumable';
import { RichTextField } from '@/plugins/rich-text';
import { SignatureField } from '@/plugins/signature';
import ImageUploadField from '@/components/fields/ImageUploadField.vue';

const ROOT_DIR = process.cwd();

const EXPECTED_PLUGIN_KEYS = [
    'slider',
    'rating',
    'color',
    'otp',
    'key-value',
    'ranking',
    'matrix',
    'rich-text',
    'markdown',
    'signature',
    'phone',
    'address-search',
    'location',
    'payment',
    'code',
    'recurrence',
    'camera-capture',
    'audio-recorder',
    'video-recorder',
    'image-annotator',
] as const;

const PLUGIN_SUBPATHS = [
    'inputs',
    'rich-text',
    'markdown',
    'matrix',
    'signature',
    'cropper',
    'phone',
    'address',
    'location',
    'payment-stripe',
    'code-editor',
    'recurrence',
    'resumable',
    'media-capture',
    'annotator',
] as const;

const STATIC_PLUGIN_IMPORT_RE =
    /(?:^|\n)\s*(?:import|export)\s+(?:type\s+)?(?:[^;'"\r\n]*|\{[^;]*\})\s*(?:from\s+)?['"](?:[^'"]*\/)?plugins(?:\/[^'"]*)?['"]/m;

const BARE_OPTIONAL_PEER_IMPORT_RE =
    /import\s*\(\s*(?:\/\*[^*]*\*+(?:[^/*][^*]*\*+)*\/\s*)*["'`](@stripe\/stripe-js|leaflet|maplibre-gl|libphonenumber-js|codemirror|@codemirror\/|rrule|tus-js-client)/;

type PackageJsonExportEntry = string | Record<string, string>;

interface PackageJsonManifest {
    exports: Record<string, PackageJsonExportEntry>;
    dependencies: Record<string, string>;
}

function readPackageJson(): PackageJsonManifest {
    const parsed: unknown = JSON.parse(readFileSync(resolve(ROOT_DIR, 'package.json'), 'utf8'));
    expect(typeof parsed === 'object' && parsed !== null).toBe(true);
    return parsed as PackageJsonManifest;
}

function escapeRegExp(value: string): string {
    return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function findAliasIndex(
    configSource: string,
    alias: string,
    syntax: 'object' | 'array',
): number {
    const pattern =
        syntax === 'object'
            ? new RegExp(`['"]${escapeRegExp(alias)}['"]\\s*:`)
            : new RegExp(`find\\s*:\\s*['"]${escapeRegExp(alias)}['"]`);
    return configSource.search(pattern);
}

function assertAliasOrdering(
    configSource: string,
    syntax: 'object' | 'array',
    configLabel: string,
): void {
    const barrelIdx = findAliasIndex(configSource, '@eidos/laravel-forms/plugins', syntax);
    const baseIdx = findAliasIndex(configSource, '@eidos/laravel-forms', syntax);
    expect(barrelIdx, `${configLabel}: missing @eidos/laravel-forms/plugins alias`).toBeGreaterThan(
        -1,
    );
    expect(
        baseIdx,
        `${configLabel}: @eidos/laravel-forms alias must appear after @eidos/laravel-forms/plugins`,
    ).toBeGreaterThan(barrelIdx);

    for (const subpath of PLUGIN_SUBPATHS) {
        const alias = `@eidos/laravel-forms/plugins/${subpath}`;
        const idx = findAliasIndex(configSource, alias, syntax);
        expect(idx, `${configLabel}: missing ${alias} alias`).toBeGreaterThan(-1);
        expect(
            idx,
            `${configLabel}: ${alias} must appear before @eidos/laravel-forms/plugins`,
        ).toBeLessThan(barrelIdx);
    }
}

interface FakeImageState {
    nextWidth: number;
    nextHeight: number;
    shouldError: boolean;
}

class FakeImage {
    onload: ((event?: Event) => void) | null = null;
    onerror: ((event?: Event) => void) | null = null;
    naturalWidth = 0;
    naturalHeight = 0;
    private currentSrc = '';

    constructor(private readonly state: FakeImageState) {}

    get src(): string {
        return this.currentSrc;
    }

    set src(value: string) {
        this.currentSrc = value;
        queueMicrotask(() => {
            if (this.state.shouldError) {
                this.onerror?.(new Event('error'));
                return;
            }
            this.naturalWidth = this.state.nextWidth;
            this.naturalHeight = this.state.nextHeight;
            this.onload?.(new Event('load'));
        });
    }
}

function makeImageField(propsOverrides: Record<string, unknown> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'image',
        name: 'banner',
        path: 'banner',
        label: 'Banner',
        placeholder: null,
        hint: null,
        tooltip: null,
        prefix: null,
        suffix: null,
        icon: null,
        copyable: false,
        columnSpan: { default: 12 },
        columnStart: null,
        labelPosition: null,
        wrapperClass: null,
        inputClass: null,
        default: null,
        required: false,
        disabled: false,
        readonly: false,
        clearWhenHidden: null,
        validateOn: null,
        validationDebounceMs: null,
        errorDisplay: null,
        inputMask: null,
        unmaskOnSubmit: true,
        deprecated: null,
        conditions: {
            visible: null,
            disabled: null,
            readonly: null,
            required: null,
            fetch: null,
        },
        overrides: [],
        props: {
            uploadEndpoint: '/_form-builder/demo/uploads/temp',
            ...propsOverrides,
        },
        options: [],
        remote: null,
    };
}

function makeFile(name: string, type = 'image/png'): File {
    return new File(['image-bytes'], name, { type });
}

function setInputFiles(input: HTMLInputElement, files: File[]): void {
    Object.defineProperty(input, 'files', {
        configurable: true,
        value: files,
    });
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

describe('plugin barrel & subpath exports', () => {
    it('exports all 20 plugin field components and creates isolated shallow copies', () => {
        expect(Object.keys(pluginFieldComponents).sort()).toEqual([...EXPECTED_PLUGIN_KEYS].sort());

        for (const key of EXPECTED_PLUGIN_KEYS) {
            expect(pluginFieldComponents[key]).toBeDefined();
        }

        const copyA = createPluginFields();
        const copyB = createPluginFields();

        expect(copyA).not.toBe(pluginFieldComponents);
        expect(copyA).not.toBe(copyB);
        expect(copyA).toEqual(pluginFieldComponents);

        delete copyA.slider;
        expect(pluginFieldComponents.slider).toBeDefined();
        expect(copyB.slider).toBeDefined();
    });

    it('resolves all subpath modules identically to the barrel export', () => {
        expect(BarrelSliderField).toBe(inputPluginComponents.slider);
        expect(BarrelMatrixField).toBe(matrixPluginComponents.matrix);
        expect(BarrelRichTextField).toBe(RichTextField);
        expect(BarrelMarkdownField).toBe(MarkdownEditorField);
        expect(BarrelSignatureField).toBe(SignatureField);
        expect(BarrelCropModal).toBe(ImageCropModal);
        expect(cropperPluginComponents).toEqual({ 'image-crop-modal': ImageCropModal });

        expect(BarrelFormPhoneInput).toBe(FormPhoneInput);
        expect(barrelUsePhoneInput).toBe(usePhoneInput);
        expect(barrelPhonePluginComponents).toBe(phonePluginComponents);
        expect(phonePluginComponents).toEqual({ phone: FormPhoneInput });

        expect(BarrelFormAddressSearch).toBe(FormAddressSearch);
        expect(barrelGenerateAddressSessionToken).toBe(generateAddressSessionToken);
        expect(barrelUseAddressLookup).toBe(useAddressLookup);
        expect(barrelAddressPluginComponents).toBe(addressPluginComponents);
        expect(addressPluginComponents).toEqual({ 'address-search': FormAddressSearch });

        expect(BarrelFormLocationPicker).toBe(FormLocationPicker);
        expect(BarrelLeafletMapAdapter).toBe(LeafletMapAdapter);
        expect(BarrelMapLibreMapAdapter).toBe(MapLibreMapAdapter);
        expect(barrelGetMapAdapter).toBe(getMapAdapter);
        expect(barrelRegisterMapAdapter).toBe(registerMapAdapter);
        expect(barrelResolveMapAdapterFromRegistry).toBe(resolveMapAdapterFromRegistry);
        expect(barrelUseLocationPicker).toBe(useLocationPicker);
        expect(barrelLocationPluginComponents).toBe(locationPluginComponents);
        expect(locationPluginComponents).toEqual({ location: FormLocationPicker });

        expect(BarrelFormPaymentField).toBe(FormPaymentField);
        expect(barrelFormatMinorAmount).toBe(formatMinorAmount);
        expect(barrelUsePaymentField).toBe(usePaymentField);
        expect(barrelPaymentPluginComponents).toBe(paymentPluginComponents);
        expect(paymentPluginComponents).toEqual({ payment: FormPaymentField });

        expect(BarrelFormCodeEditor).toBe(FormCodeEditor);
        expect(barrelGetUtf8ByteLength).toBe(getUtf8ByteLength);
        expect(barrelLintJsonSource).toBe(lintJsonSource);
        expect(barrelUseCodeEditor).toBe(useCodeEditor);
        expect(barrelCodeEditorPluginComponents).toBe(codeEditorPluginComponents);
        expect(codeEditorPluginComponents).toEqual({ code: FormCodeEditor });

        expect(BarrelFormRecurrenceField).toBe(FormRecurrenceField);
        expect(barrelExpandOccurrences).toBe(expandOccurrences);
        expect(barrelLocalEndOfDayToUtcUntil).toBe(localEndOfDayToUtcUntil);
        expect(barrelParseICalendar).toBe(parseICalendar);
        expect(barrelParseRrule).toBe(parseRrule);
        expect(barrelSerializeRrule).toBe(serializeRrule);
        expect(barrelSummarizeRecurrence).toBe(summarizeRecurrence);
        expect(barrelToICalendar).toBe(toICalendar);
        expect(barrelUseRecurrence).toBe(useRecurrence);
        expect(barrelValidateRecurrenceRule).toBe(validateRecurrenceRule);
        expect(barrelRecurrencePluginComponents).toBe(recurrencePluginComponents);
        expect(recurrencePluginComponents).toEqual({ recurrence: FormRecurrenceField });

        expect(barrelUseResumableUpload).toBe(useResumableUpload);
        expect(barrelCreateTusClient).toBe(createTusClient);
        expect(barrelCreateS3MultipartClient).toBe(createS3MultipartClient);
        expect(barrelCreateUploadIndexedDbStore).toBe(createUploadIndexedDbStore);
        expect(barrelResumablePluginHelpers).toBe(resumablePluginHelpers);
        expect(resumablePluginHelpers.useResumableUpload).toBe(useResumableUpload);

        expect(BarrelFormCameraCapture).toBe(FormCameraCapture);
        expect(BarrelFormAudioRecorder).toBe(FormAudioRecorder);
        expect(BarrelFormVideoRecorder).toBe(FormVideoRecorder);
        expect(barrelUseMediaCapture).toBe(useMediaCapture);
        expect(barrelUseMediaRecorder).toBe(useMediaRecorder);
        expect(barrelMediaCapturePluginComponents).toBe(mediaCapturePluginComponents);
        expect(mediaCapturePluginComponents).toEqual({
            'camera-capture': FormCameraCapture,
            'audio-recorder': FormAudioRecorder,
            'video-recorder': FormVideoRecorder,
        });

        expect(BarrelFormImageAnnotator).toBe(FormImageAnnotator);
        expect(barrelUseImageAnnotator).toBe(useImageAnnotator);
        expect(barrelAnnotatorPluginComponents).toBe(annotatorPluginComponents);
        expect(annotatorPluginComponents).toEqual({ 'image-annotator': FormImageAnnotator });
    });

    it('orders aliases longest-prefix-first in vitest.config.ts and demo/vite.config.ts', () => {
        const vitestConfig = readFileSync(resolve(ROOT_DIR, 'vitest.config.ts'), 'utf8');
        assertAliasOrdering(vitestConfig, 'object', 'vitest.config.ts');

        const demoViteConfig = readFileSync(resolve(ROOT_DIR, 'demo/vite.config.ts'), 'utf8');
        assertAliasOrdering(demoViteConfig, 'array', 'demo/vite.config.ts');

        const demoBaseIdx = findAliasIndex(demoViteConfig, '@eidos/laravel-forms', 'array');
        for (const extraSubpath of [
            '@eidos/laravel-forms/dev',
            '@eidos/laravel-forms/icons/lucide',
            '@eidos/laravel-forms/theme.css',
        ]) {
            const idx = findAliasIndex(demoViteConfig, extraSubpath, 'array');
            expect(idx, `demo/vite.config.ts: missing ${extraSubpath} alias`).toBeGreaterThan(-1);
            expect(
                idx,
                `demo/vite.config.ts: ${extraSubpath} must appear before @eidos/laravel-forms`,
            ).toBeLessThan(demoBaseIdx);
        }

        const rootAtIdx = findAliasIndex(demoViteConfig, '@', 'array');
        expect(rootAtIdx, 'demo/vite.config.ts: missing @ alias').toBeGreaterThan(demoBaseIdx);
    });

    it('declares package.json subpath exports pointing to dist/plugins/* with zero added runtime deps', () => {
        const pkg = readPackageJson();

        expect(Object.keys(pkg.dependencies).sort()).toEqual(['clsx', 'tailwind-merge']);
        expect(pkg.exports['.']).toEqual({
            types: './dist/index.d.ts',
            import: './dist/index.js',
            require: './dist/index.cjs',
        });
        expect(pkg.exports['./dev']).toEqual({
            types: './dist/dev.d.ts',
            import: './dist/dev.js',
            require: './dist/dev.cjs',
        });
        expect(pkg.exports['./icons/lucide']).toEqual({
            types: './dist/icons/lucide.d.ts',
            import: './dist/icons/lucide.js',
            require: './dist/icons/lucide.cjs',
        });
        expect(pkg.exports['./theme.css']).toBe('./resources/css/theme.css');

        const expectedSubpaths: Array<[string, string]> = [
            ['./plugins', 'index'],
            ...PLUGIN_SUBPATHS.map((subpath): [string, string] => [`./plugins/${subpath}`, subpath]),
        ];

        for (const [subpath, fileStem] of expectedSubpaths) {
            expect(pkg.exports[subpath]).toEqual({
                types: `./dist/plugins/${fileStem}.d.ts`,
                import: `./dist/plugins/${fileStem}.js`,
                require: `./dist/plugins/${fileStem}.cjs`,
            });
        }
    });

    it('has every package.json exports[*].{types,import,require} target file on disk in dist/', () => {
        const pkg = readPackageJson();
        const missingTargets: string[] = [];

        for (const [subpath, target] of Object.entries(pkg.exports)) {
            if (typeof target === 'string') {
                if (!existsSync(resolve(ROOT_DIR, target))) {
                    missingTargets.push(`${subpath}: ${target}`);
                }
                continue;
            }

            for (const condition of ['types', 'import', 'require'] as const) {
                const filePath = target[condition];
                if (typeof filePath !== 'string') {
                    missingTargets.push(`${subpath}.${condition}: <missing export entry>`);
                    continue;
                }
                if (!existsSync(resolve(ROOT_DIR, filePath))) {
                    missingTargets.push(`${subpath}.${condition}: ${filePath}`);
                }
            }
        }

        expect(
            missingTargets,
            `Missing built export targets on disk (run "pnpm run build" first):\n${missingTargets.join('\n')}`,
        ).toEqual([]);
    });

    it('contains zero bare static optional-peer import() specifiers in dist/plugins/*.{js,cjs}', () => {
        const distPluginsDir = resolve(ROOT_DIR, 'dist/plugins');
        expect(
            existsSync(distPluginsDir),
            'dist/plugins/ is missing (run "pnpm run build" first)',
        ).toBe(true);

        const bundleFiles = readdirSync(distPluginsDir)
            .filter((name) => name.endsWith('.js') || name.endsWith('.cjs'))
            .sort();
        expect(bundleFiles.length, 'dist/plugins/ must contain built .js/.cjs bundles').toBeGreaterThan(
            0,
        );

        const pkg = readPackageJson();
        const missingBundles: string[] = [];
        for (const [subpath, target] of Object.entries(pkg.exports)) {
            if (
                (subpath !== './plugins' && !subpath.startsWith('./plugins/')) ||
                typeof target === 'string'
            ) {
                continue;
            }
            for (const condition of ['import', 'require'] as const) {
                const rel = target[condition];
                if (typeof rel !== 'string') {
                    missingBundles.push(`${subpath}.${condition}: <missing export entry>`);
                    continue;
                }
                const fileName = rel.replace(/^\.\/dist\/plugins\//, '');
                if (!bundleFiles.includes(fileName)) {
                    missingBundles.push(`${subpath}.${condition}: ${rel}`);
                }
            }
        }
        expect(missingBundles, `Missing plugin bundles in dist/plugins:\n${missingBundles.join('\n')}`).toEqual(
            [],
        );

        const globalPattern = new RegExp(BARE_OPTIONAL_PEER_IMPORT_RE.source, 'g');
        const offenders: string[] = [];
        for (const fileName of bundleFiles) {
            const source = readFileSync(resolve(distPluginsDir, fileName), 'utf8');
            for (const match of source.matchAll(globalPattern)) {
                offenders.push(`${fileName}: ${match[0]}`);
            }
        }

        expect(
            offenders,
            `Bare static optional-peer import() found in built plugin bundles:\n${offenders.join('\n')}`,
        ).toEqual([]);
    });
});

describe('core bundle isolation', () => {
    it.each([
        'resources/js/index.ts',
        'resources/js/registry/defaults.ts',
        'resources/js/components/fields/ImageUploadField.vue',
    ])('%s contains zero static imports from plugins/', (relativePath) => {
        const source = readFileSync(resolve(ROOT_DIR, relativePath), 'utf8');
        expect(source).not.toMatch(STATIC_PLUGIN_IMPORT_RE);
    });
});

describe('registry components hook', () => {
    const ParentModal = defineComponent({ name: 'ParentCropModal', render: () => h('div') });
    const OverrideModal = defineComponent({ name: 'OverrideCropModal', render: () => h('div') });
    const ExtraWidget = defineComponent({ name: 'ExtraWidget', render: () => h('div') });
    const CustomAlert = defineComponent({ name: 'CustomAlert', render: () => h('div') });

    it('registers and resolves arbitrary components via createRegistry', () => {
        const registry = createRegistry({
            components: { 'image-crop-modal': ParentModal },
        });

        expect(registry.resolveComponent('image-crop-modal')).toBe(ParentModal);
        expect(registry.resolveComponent('missing-component')).toBeNull();

        registry.registerComponent('extra-widget', ExtraWidget);
        expect(registry.resolveComponent('extra-widget')).toBe(ExtraWidget);
    });

    it('inherits parent components and applies override precedence in createMergedRegistry without mutating parent', () => {
        const parent = createRegistry({
            components: {
                'image-crop-modal': ParentModal,
                'extra-widget': ExtraWidget,
            },
        });

        const merged = createMergedRegistry(parent, {
            components: {
                'image-crop-modal': OverrideModal,
                alert: CustomAlert,
            },
        });

        expect(merged.resolveComponent('image-crop-modal')).toBe(OverrideModal);
        expect(merged.resolveComponent('extra-widget')).toBe(ExtraWidget);
        expect(merged.resolveDisplay('alert')).toBe(CustomAlert);
        expect(parent.resolveComponent('image-crop-modal')).toBe(ParentModal);
    });
});

describe('ImageUploadField optional image-crop-modal seam', () => {
    const wrappers: VueWrapper[] = [];
    const imageState: FakeImageState = {
        nextWidth: 1600,
        nextHeight: 1200,
        shouldError: false,
    };

    const originalCreateObjectURL = URL.createObjectURL;
    const originalRevokeObjectURL = URL.revokeObjectURL;
    const originalImage = globalThis.Image;

    const StubCropModal = defineComponent({
        name: 'StubCropModal',
        props: {
            open: { type: Boolean, required: true },
            file: { type: Object as PropType<File | null>, default: null },
            aspectRatio: { type: Number as PropType<number | null>, default: null },
            aspectRatioLabel: { type: String as PropType<string | null>, default: null },
            aspectRatioTolerance: { type: Number, default: undefined },
        },
        emits: ['update:open', 'crop', 'cancel'],
        setup(props, { emit }) {
            return () =>
                props.open
                    ? h('div', { 'data-testid': 'stub-crop-modal' }, [
                          h('span', { 'data-testid': 'crop-ratio-label' }, props.aspectRatioLabel ?? ''),
                          h(
                              'button',
                              {
                                  type: 'button',
                                  'data-testid': 'confirm-crop',
                                  onClick: () => {
                                      const cropped = new File(['cropped'], 'cropped-banner.png', {
                                          type: 'image/png',
                                      });
                                      emit('crop', cropped);
                                      emit('update:open', false);
                                  },
                              },
                              'Apply crop',
                          ),
                          h(
                              'button',
                              {
                                  type: 'button',
                                  'data-testid': 'cancel-crop',
                                  onClick: () => {
                                      emit('cancel');
                                      emit('update:open', false);
                                  },
                              },
                              'Cancel',
                          ),
                      ])
                    : null;
        },
    });

    let fetchSpy: ReturnType<typeof vi.fn<typeof fetch>>;
    let revokeSpy: ReturnType<typeof vi.fn<(url: string) => void>>;

    beforeEach(() => {
        imageState.nextWidth = 1600;
        imageState.nextHeight = 1200;
        imageState.shouldError = false;

        revokeSpy = vi.fn<(url: string) => void>();
        URL.createObjectURL = vi.fn(() => 'blob:mock-image');
        URL.revokeObjectURL = revokeSpy;
        globalThis.Image = class extends FakeImage {
            constructor() {
                super(imageState);
            }
        } as unknown as typeof Image;

        fetchSpy = vi.fn<typeof fetch>().mockImplementation(async (_input, init) => {
            const body = init?.body as FormData | undefined;
            const file = body?.get('file') as File | null;
            return new Response(
                JSON.stringify({
                    token: 'tmp_abc123',
                    name: file?.name ?? 'uploaded.png',
                    size: file?.size ?? 10,
                    mime: file?.type ?? 'image/png',
                    width: 1600,
                    height: 900,
                    previewUrl: '/preview/tmp_abc123',
                }),
                { status: 200, headers: { 'content-type': 'application/json' } },
            );
        });
        vi.stubGlobal('fetch', fetchSpy);
    });

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        URL.createObjectURL = originalCreateObjectURL;
        URL.revokeObjectURL = originalRevokeObjectURL;
        globalThis.Image = originalImage;
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    function mountImageField(options: {
        withCropper?: boolean;
        fieldProps?: Record<string, unknown>;
    } = {}) {
        const context = createFormBuilderContext(
            options.withCropper
                ? { components: { 'image-crop-modal': StubCropModal } }
                : {},
        );

        const wrapper = mount(ImageUploadField, {
            props: {
                field: makeImageField(options.fieldProps),
                modelValue: null,
                id: 'banner',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
            global: {
                provide: {
                    [FORM_BUILDER_PLUGIN_KEY as symbol]: context,
                },
            },
        });
        wrappers.push(wrapper);
        return wrapper;
    }

    it('opens the registered image-crop-modal on aspect mismatch and uploads the cropped File on @crop', async () => {
        imageState.nextWidth = 1000;
        imageState.nextHeight = 1000; // 1:1 != 16:9

        const wrapper = mountImageField({
            withCropper: true,
            fieldProps: {
                cropper: true,
                aspectRatio: 16 / 9,
                aspectRatioLabel: '16:9',
                aspectRatioTolerance: 0.02,
            },
        });

        const input = wrapper.get('input[type="file"]').element as HTMLInputElement;
        setInputFiles(input, [makeFile('square.png')]);
        await wrapper.get('input[type="file"]').trigger('change');
        await flush();

        expect(fetchSpy).not.toHaveBeenCalled();
        const modal = wrapper.getComponent(StubCropModal);
        expect(modal.props('open')).toBe(true);
        expect(modal.props('file')?.name).toBe('square.png');
        expect(modal.props('aspectRatio')).toBeCloseTo(16 / 9);
        expect(modal.props('aspectRatioLabel')).toBe('16:9');
        expect(modal.props('aspectRatioTolerance')).toBe(0.02);
        expect(revokeSpy).toHaveBeenCalledWith('blob:mock-image');

        await wrapper.get('[data-testid="confirm-crop"]').trigger('click');
        await flush();

        expect(fetchSpy).toHaveBeenCalledTimes(1);
        const body = fetchSpy.mock.calls[0]?.[1]?.body as FormData;
        const uploadedFile = body.get('file') as File;
        expect(uploadedFile.name).toBe('cropped-banner.png');
        expect(wrapper.find('[data-testid="stub-crop-modal"]').exists()).toBe(false);
        expect(wrapper.emitted('update:modelValue')?.[0]?.[0]).toMatchObject({
            token: 'tmp_abc123',
            name: 'cropped-banner.png',
        });
    });

    it('skips uploading and closes modal when @cancel is emitted', async () => {
        imageState.nextWidth = 800;
        imageState.nextHeight = 800;

        const wrapper = mountImageField({
            withCropper: true,
            fieldProps: { cropper: true, aspectRatio: 16 / 9, aspectRatioLabel: '16:9' },
        });

        const input = wrapper.get('input[type="file"]').element as HTMLInputElement;
        setInputFiles(input, [makeFile('square.png')]);
        await wrapper.get('input[type="file"]').trigger('change');
        await flush();

        expect(wrapper.find('[data-testid="stub-crop-modal"]').exists()).toBe(true);
        await wrapper.get('[data-testid="cancel-crop"]').trigger('click');
        await flush();

        expect(wrapper.find('[data-testid="stub-crop-modal"]').exists()).toBe(false);
        expect(fetchSpy).not.toHaveBeenCalled();
        expect(wrapper.emitted('update:modelValue')).toBeUndefined();
    });

    it('uploads directly without opening the crop modal when aspect ratio matches within tolerance', async () => {
        imageState.nextWidth = 1600;
        imageState.nextHeight = 900;

        const wrapper = mountImageField({
            withCropper: true,
            fieldProps: { cropper: true, aspectRatio: 16 / 9, aspectRatioTolerance: 0.02 },
        });

        const input = wrapper.get('input[type="file"]').element as HTMLInputElement;
        setInputFiles(input, [makeFile('wide.png')]);
        await wrapper.get('input[type="file"]').trigger('change');
        await flush();

        expect(wrapper.find('[data-testid="stub-crop-modal"]').exists()).toBe(false);
        expect(fetchSpy).toHaveBeenCalledTimes(1);
        const body = fetchSpy.mock.calls[0]?.[1]?.body as FormData;
        expect((body.get('file') as File).name).toBe('wide.png');
    });

    it('uploads directly when cropper is explicitly disabled', async () => {
        imageState.nextWidth = 800;
        imageState.nextHeight = 800;

        const wrapper = mountImageField({
            withCropper: true,
            fieldProps: { aspectRatio: 16 / 9, cropper: false },
        });

        const input = wrapper.get('input[type="file"]').element as HTMLInputElement;
        setInputFiles(input, [makeFile('square.png')]);
        await wrapper.get('input[type="file"]').trigger('change');
        await flush();

        expect(wrapper.find('[data-testid="stub-crop-modal"]').exists()).toBe(false);
        expect(fetchSpy).toHaveBeenCalledTimes(1);
    });

    it('opens the crop modal directly with null aspectRatio for free-form cropping when cropper is true and aspectRatio is null', async () => {
        const wrapper = mountImageField({
            withCropper: true,
            fieldProps: { cropper: true, aspectRatio: null },
        });

        const input = wrapper.get('input[type="file"]').element as HTMLInputElement;
        setInputFiles(input, [makeFile('freeform.png')]);
        await wrapper.get('input[type="file"]').trigger('change');
        await flush();

        expect(fetchSpy).not.toHaveBeenCalled();
        const modal = wrapper.getComponent(StubCropModal);
        expect(modal.props('open')).toBe(true);
        expect(modal.props('aspectRatio')).toBeNull();

        await wrapper.get('[data-testid="confirm-crop"]').trigger('click');
        await flush();

        expect(fetchSpy).toHaveBeenCalledTimes(1);
        const body = fetchSpy.mock.calls[0]?.[1]?.body as FormData;
        expect((body.get('file') as File).name).toBe('cropped-banner.png');
    });

    it('bypasses the crop modal when cropper is undefined', async () => {
        imageState.nextWidth = 800;
        imageState.nextHeight = 800;

        const wrapper = mountImageField({
            withCropper: true,
            fieldProps: { aspectRatio: 16 / 9 },
        });

        const input = wrapper.get('input[type="file"]').element as HTMLInputElement;
        setInputFiles(input, [makeFile('square.png')]);
        await wrapper.get('input[type="file"]').trigger('change');
        await flush();

        expect(wrapper.find('[data-testid="stub-crop-modal"]').exists()).toBe(false);
        expect(fetchSpy).toHaveBeenCalledTimes(1);
    });

    it('uploads directly without error when no image-crop-modal is registered', async () => {
        imageState.nextWidth = 800;
        imageState.nextHeight = 800;

        const wrapper = mountImageField({
            withCropper: false,
            fieldProps: { cropper: true, aspectRatio: 16 / 9 },
        });

        const input = wrapper.get('input[type="file"]').element as HTMLInputElement;
        setInputFiles(input, [makeFile('square.png')]);
        await wrapper.get('input[type="file"]').trigger('change');
        await flush();

        expect(fetchSpy).toHaveBeenCalledTimes(1);
        expect(URL.createObjectURL).toHaveBeenCalledTimes(1); // Only preview URL inside uploadSingleFile
    });

    it('deletes stale multi-file completed uploads and skips committing them after unmount or superseding batch', async () => {
        const pendingResolvers: Array<() => void> = [];
        fetchSpy.mockImplementation((_input, init) => {
            if (init?.method === 'DELETE') {
                return Promise.resolve(new Response(null, { status: 204 }));
            }
            const body = init?.body as FormData | undefined;
            const file = body?.get('file') as File | null;
            return new Promise<Response>((resolve) => {
                pendingResolvers.push(() => {
                    resolve(
                        new Response(
                            JSON.stringify({
                                token: `tmp_${file?.name ?? 'x'}`,
                                name: file?.name ?? 'uploaded.png',
                                size: file?.size ?? 10,
                                mime: file?.type ?? 'image/png',
                                width: 800,
                                height: 600,
                                previewUrl: '/preview/tmp_x',
                            }),
                            { status: 200, headers: { 'content-type': 'application/json' } },
                        ),
                    );
                });
            });
        });

        const wrapper = mountImageField({
            fieldProps: { multiple: true, maxFiles: 2 },
        });

        const input = wrapper.get('input[type="file"]').element as HTMLInputElement;
        setInputFiles(input, [makeFile('first.png'), makeFile('second.png')]);
        await wrapper.get('input[type="file"]').trigger('change');
        await flush();

        wrapper.unmount();
        pendingResolvers.shift()?.();
        await flush();

        expect(wrapper.emitted('update:modelValue')).toBeUndefined();
        const deleteCall = fetchSpy.mock.calls.find(([, init]) => init?.method === 'DELETE');
        expect(deleteCall?.[0]).toBe('/_form-builder/demo/uploads/temp/tmp_first.png');
    });
});
