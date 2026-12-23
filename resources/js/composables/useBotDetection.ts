import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import {
    BOT_CLEARANCE_HEADER,
    CONTEXT_TOKEN_HEADER,
    FORM_BUILDER_HEADER,
    FormHttpError,
    formFetch,
    getCsrfHeaders,
    isAbortError,
    type FormFetchOptions,
} from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    BotClientDriver,
    BotClientError,
    BotClientStatus,
    BotConsentAdapter,
    BotConsentDescriptor,
    BotDetectionSchema,
    BotDetectorDescriptor,
    BotDetectorPayload,
    BotDisclosure,
    BotDisclosureLink,
    BotDriverContext,
    BotDriverLoader,
    BotEndpoint,
    BotErrorDetails,
    BotFormErrorCode,
    BotPayload,
    BotProtectionMode,
    BotStepUpDescriptor,
    FakeDescriptor,
    HcaptchaDescriptor,
    HoneypotDescriptor,
    RecaptchaDescriptor,
    TurnstileDescriptor,
} from '../types/bot-detection';
import type { FormSchema } from '../types/schema';

export { BOT_CLEARANCE_HEADER, CONTEXT_TOKEN_HEADER, FORM_BUILDER_HEADER };

export type {
    BotClientDriver,
    BotClientError,
    BotClientStatus,
    BotConsentAdapter,
    BotConsentDescriptor,
    BotDetectionSchema,
    BotDetectorDescriptor,
    BotDetectorPayload,
    BotDisclosure,
    BotDisclosureLink,
    BotDriverContext,
    BotDriverLoader,
    BotEndpoint,
    BotErrorDetails,
    BotFormErrorCode,
    BotPayload,
    BotProtectionMode,
    BotStepUpDescriptor,
    FakeDescriptor,
    HcaptchaDescriptor,
    HoneypotDescriptor,
    RecaptchaDescriptor,
    TurnstileDescriptor,
};

export type FormSchemaWithBotDetection = FormSchema & {
    botDetection?: BotDetectionSchema | null;
};

const BOT_FORM_ERROR_CODES = new Set<string>([
    'bot_check_failed',
    'bot_challenge_required',
    'bot_clearance_required',
    'bot_unavailable',
    'bot_unavailable_client',
]);

export function isBotFormErrorCode(code: string | null | undefined): code is BotFormErrorCode {
    return typeof code === 'string' && BOT_FORM_ERROR_CODES.has(code);
}

export interface UseBotDetectionOptions {
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    botDetection?: MaybeRefOrGetter<BotDetectionSchema | null | undefined>;
    cspNonce?: string | null;
    locale?: string;
    consent?: BotConsentAdapter | null;
    fetchImpl?: typeof fetch;
    now?: () => number;
    onAutoResubmit?: () => void | Promise<void>;
    onStatusChange?: (payload: {
        formId: string;
        detector: string;
        status: BotClientStatus;
    }) => void;
    onChallenge?: (payload: { formId: string; detector: string }) => void;
    onBlocked?: (payload: { formId: string; code: BotFormErrorCode }) => void;
    loadDriver?: (driver: string) => Promise<BotClientDriver>;
}

export interface UseBotDetection {
    formId: ComputedRef<string>;
    status: Readonly<Ref<BotClientStatus>>;
    enabled: ComputedRef<boolean>;
    loadMode: ComputedRef<BotDetectionSchema['load'] | null>;
    challengeRequired: Readonly<Ref<boolean>>;
    consentRequired: Readonly<Ref<boolean>>;
    error: Readonly<Ref<BotFormErrorCode | null>>;
    errorMessage: Readonly<Ref<string | null>>;
    liveAnnouncement: Readonly<Ref<string>>;
    disclosure: ComputedRef<BotDisclosure | null>;
    consent: ComputedRef<BotConsentDescriptor | null>;
    detectors: ComputedRef<readonly BotDetectorDescriptor[]>;
    stepUpDescriptor: ComputedRef<BotStepUpDescriptor | null>;
    honeypotValues: Readonly<Ref<Record<string, string>>>;
    endpointMode: (endpoint: BotEndpoint) => BotProtectionMode;
    load: () => Promise<void>;
    getPayload: (endpoint: BotEndpoint) => Promise<BotPayload | null>;
    handleError: (
        code: BotFormErrorCode,
        details?: BotErrorDetails,
    ) => Promise<'retry' | 'challenge' | 'fail'>;
    getClearance: () => Promise<string>;
    clearClearance: () => void;
    fetchWithClearance: <T = unknown>(
        url: string,
        endpoint: BotEndpoint,
        options?: FormFetchOptions,
    ) => Promise<T>;
    grantConsent: () => Promise<boolean>;
    mountWidget: (name: string, el: HTMLElement | null) => Promise<void>;
    setHoneypotValue: (name: string, value: string) => void;
    reset: () => void;
    dispose: () => void;
}

interface ClearanceEntry {
    clearance: string;
    expiresAtMs: number;
    scopes: string[];
}

interface ClearanceResponseBody {
    clearance?: unknown;
    expiresAt?: unknown;
    scopes?: unknown;
}

const DEFAULT_CLEARANCE_TTL_MS = 900_000;
const CLEARANCE_EXPIRY_BUFFER_MS = 5_000;
const DEFAULT_CLIENT_TIMEOUT_MS = 8_000;

export const DEFAULT_RECAPTCHA_DISCLOSURE: BotDisclosure = {
    key: 'form-builder::form-builder.bot_detection.disclosure.recaptcha',
    text: 'This site is protected by reCAPTCHA and the Google Privacy Policy and Terms of Service apply.',
    links: [
        { label: 'Privacy Policy', url: 'https://policies.google.com/privacy' },
        { label: 'Terms of Service', url: 'https://policies.google.com/terms' },
    ],
};

function readStringProp(target: object, key: string): string {
    const value: unknown = Reflect.get(target, key);
    return typeof value === 'string' ? value : '';
}

function readRenderProp(target: object, key: string): unknown {
    const render: unknown = Reflect.get(target, 'render');
    if (typeof render !== 'object' || render === null) {
        return undefined;
    }
    return Reflect.get(render, key);
}

function createFakeDriver(): BotClientDriver {
    let token = 'fake-pass';
    let onTokenCb: ((value: string | null) => void) | null = null;
    let onStatusCb: ((status: BotClientStatus) => void) | null = null;

    return {
        async load(descriptor: BotDetectorDescriptor, ctx: BotDriverContext): Promise<void> {
            const rawToken = readStringProp(descriptor, 'token');
            token = rawToken.length > 0 ? rawToken : 'fake-pass';
            onTokenCb = ctx.onToken;
            onStatusCb = ctx.onStatus;
            ctx.onStatus('ready');
        },
        async payload(): Promise<BotDetectorPayload> {
            onTokenCb?.(token);
            onStatusCb?.('verified');
            return {
                driver: 'fake',
                token,
            };
        },
        reset(): void {
            onTokenCb?.(null);
        },
        destroy(): void {
            onTokenCb = null;
            onStatusCb = null;
        },
    };
}

const customDriverLoaders = new Map<string, BotDriverLoader>();

export function registerBotDriver(name: string, loader: BotDriverLoader): void {
    if (name.trim().length > 0) {
        customDriverLoaders.set(name.trim(), loader);
    }
}

async function defaultLoadDriver(driver: string): Promise<BotClientDriver> {
    const custom = customDriverLoaders.get(driver);
    if (custom) {
        return await custom();
    }

    switch (driver) {
        case 'honeypot': {
            const mod = await import('../bot-detection/drivers/honeypot');
            return mod.createHoneypotDriver();
        }
        case 'recaptcha': {
            const mod = await import('../bot-detection/drivers/recaptcha');
            return mod.createRecaptchaDriver();
        }
        case 'turnstile': {
            const mod = await import('../bot-detection/drivers/turnstile');
            return mod.createTurnstileDriver();
        }
        case 'hcaptcha': {
            const mod = await import('../bot-detection/drivers/hcaptcha');
            return mod.createHcaptchaDriver();
        }
        case 'fake':
            return createFakeDriver();
        default:
            throw new Error(`Unsupported bot detection driver: ${driver}`);
    }
}

function isLocalDriver(driver: string): boolean {
    return driver === 'honeypot' || driver === 'fake' || driver === 'null';
}

function isVisibleInteractiveDescriptor(descriptor: BotDetectorDescriptor): boolean {
    if (descriptor.driver === 'recaptcha') {
        const version = readStringProp(descriptor, 'version');
        const enterpriseKeyType = readStringProp(descriptor, 'enterpriseKeyType');
        return version === 'v2_checkbox' || (version === 'enterprise' && enterpriseKeyType === 'checkbox');
    }
    if (descriptor.driver === 'turnstile') {
        return readRenderProp(descriptor, 'appearance') !== 'execute';
    }
    if (descriptor.driver === 'hcaptcha') {
        return readRenderProp(descriptor, 'size') !== 'invisible';
    }
    return false;
}

function isHoneypotDriverInstance(
    driver: BotClientDriver,
): driver is BotClientDriver & { setValue: (value: string) => void } {
    return typeof Reflect.get(driver, 'setValue') === 'function';
}

function detectColorScheme(): 'light' | 'dark' {
    if (typeof document !== 'undefined' && document.documentElement.classList.contains('dark')) {
        return 'dark';
    }
    if (typeof window !== 'undefined' && typeof window.matchMedia === 'function') {
        return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }
    return 'light';
}

function hasHiddenRecaptchaBadge(botConfig: BotDetectionSchema | null | undefined): boolean {
    if (!botConfig) {
        return false;
    }
    return botConfig.detectors.some(
        (d) => d.driver === 'recaptcha' && readRenderProp(d, 'badge') === 'hidden',
    );
}

function buildDescriptorFingerprint(botConfig: BotDetectionSchema | null | undefined): string {
    if (!botConfig) {
        return '';
    }
    const parts = botConfig.detectors.map((d) => {
        const siteKey = readStringProp(d, 'siteKey');
        const nonce = readStringProp(d, 'nonce');
        const token = readStringProp(d, 'token');
        return `${d.name}:${d.driver}:${siteKey}:${nonce}:${token}`;
    });
    if (botConfig.stepUp) {
        const s = botConfig.stepUp;
        const siteKey = readStringProp(s, 'siteKey');
        const nonce = readStringProp(s, 'nonce');
        parts.push(`stepUp:${s.name}:${s.driver}:${siteKey}:${nonce}`);
    }
    return parts.join('|');
}

function defaultErrorMessage(code: BotFormErrorCode, reason?: string): string {
    if (code === 'bot_challenge_required') {
        return "Please confirm you're human to continue.";
    }
    if (code === 'bot_unavailable') {
        return 'Verification is temporarily unavailable. Please try again in a few minutes.';
    }
    if (code === 'bot_unavailable_client') {
        if (reason === 'consent_denied') {
            return 'Without verification we cannot accept this form online. Please contact us another way.';
        }
        return 'Verification could not load. Please disable content blockers for this site or try another browser.';
    }
    if (code === 'bot_clearance_required') {
        return 'Verification is required. Please try submitting again.';
    }
    if (reason === 'token_required') {
        return 'Verification is required. Please try submitting again.';
    }
    if (reason === 'token_expired') {
        return 'Verification expired. Please complete it again.';
    }
    return 'We could not verify your submission. Please try again later.';
}

function withTimeout<T>(promise: Promise<T>, timeoutMs: number, label: string): Promise<T> {
    if (!Number.isFinite(timeoutMs) || timeoutMs <= 0) {
        return promise;
    }
    return new Promise<T>((resolve, reject) => {
        const timerId = setTimeout(() => {
            reject(new Error(`Timed out after ${timeoutMs} ms: ${label}`));
        }, timeoutMs);

        promise.then(
            (value) => {
                clearTimeout(timerId);
                resolve(value);
            },
            (err: unknown) => {
                clearTimeout(timerId);
                reject(err);
            },
        );
    });
}

function parseClearanceExpiry(raw: unknown, nowMs: number): number {
    if (typeof raw === 'string') {
        const parsed = Date.parse(raw);
        if (Number.isFinite(parsed) && parsed > nowMs) {
            return parsed;
        }
    }
    return nowMs + DEFAULT_CLEARANCE_TTL_MS;
}

const clearanceCacheByFormId = new Map<string, ClearanceEntry>();

/**
 * Clears all in-memory bot clearance tokens (intended for unit tests).
 */
export function resetBotClearanceCache(): void {
    clearanceCacheByFormId.clear();
}

export function useBotDetection(
    schemaSource: MaybeRefOrGetter<FormSchemaWithBotDetection | null | undefined>,
    options: UseBotDetectionOptions = {},
): UseBotDetection {
    const getNow = options.now ?? Date.now;
    const resolveDriverFn = options.loadDriver ?? defaultLoadDriver;
    const locale = options.locale ?? 'en';

    const status = shallowRef<BotClientStatus>('idle');
    const challengeRequired = shallowRef(false);
    const consentRequired = shallowRef(false);
    const error = shallowRef<BotFormErrorCode | null>(null);
    const errorMessage = shallowRef<string | null>(null);
    const liveAnnouncement = shallowRef('');
    const honeypotValues = shallowRef<Record<string, string>>({});

    const schemaRef = computed<FormSchemaWithBotDetection | null>(
        () => toValue(schemaSource) ?? null,
    );
    const botConfig = computed<BotDetectionSchema | null>(() => {
        if (options.botDetection !== undefined) {
            const override = toValue(options.botDetection);
            if (override !== undefined) {
                return override;
            }
        }
        return schemaRef.value?.botDetection ?? null;
    });
    const formId = computed<string>(() => schemaRef.value?.id ?? 'form');
    const contextToken = computed<string>(() => {
        const explicit =
            options.contextToken !== undefined ? toValue(options.contextToken) : undefined;
        return explicit ?? schemaRef.value?.contextToken ?? '';
    });
    const enabled = computed<boolean>(() => botConfig.value !== null && botConfig.value.detectors.length > 0);
    const loadMode = computed<BotDetectionSchema['load'] | null>(() => botConfig.value?.load ?? null);
    const detectors = computed<readonly BotDetectorDescriptor[]>(
        () => botConfig.value?.detectors ?? [],
    );
    const stepUpDescriptor = computed<BotStepUpDescriptor | null>(
        () => botConfig.value?.stepUp ?? null,
    );
    const consent = computed<BotConsentDescriptor | null>(
        () => botConfig.value?.consent ?? null,
    );
    const disclosure = computed<BotDisclosure | null>(() => {
        const cfg = botConfig.value;
        if (!cfg) {
            return null;
        }
        if (cfg.disclosure) {
            return cfg.disclosure;
        }
        if (hasHiddenRecaptchaBadge(cfg)) {
            return DEFAULT_RECAPTCHA_DISCLOSURE;
        }
        return null;
    });

    const driverInstances = new Map<string, BotClientDriver>();
    const loadedDrivers = new WeakSet<BotClientDriver>();
    const driverFingerprints = new Map<string, string>();
    const pendingWidgetEls = new Map<string, HTMLElement>();
    const mountedWidgets = new Map<string, { driver: BotClientDriver; el: HTMLElement }>();
    let stepUpDriver: BotClientDriver | null = null;
    let stepUpLoadPromise: Promise<void> | null = null;
    let stepUpToken: string | null = null;
    let loadPromise: Promise<void> | null = null;
    let inFlightClearance: Promise<string> | null = null;
    let inFlightClearanceKey: string | null = null;
    let consentGrantedState: boolean | null = null;
    let consentUnsubscribe: (() => void) | null = null;
    let autoRetriedExpired = false;
    let disposed = false;

    function announce(message: string): void {
        if (!disposed) {
            liveAnnouncement.value = message;
        }
    }

    function setDetectorStatus(detectorName: string, nextStatus: BotClientStatus): void {
        if (disposed) {
            return;
        }
        options.onStatusChange?.({
            formId: formId.value,
            detector: detectorName,
            status: nextStatus,
        });

        if (challengeRequired.value && nextStatus === 'expired') {
            status.value = 'expired';
            announce('Verification expired. Please complete it again.');
            return;
        }

        if (!challengeRequired.value || nextStatus === 'verified' || nextStatus === 'error') {
            status.value = nextStatus;
        }
    }

    function createDriverContext(detectorName: string, isStepUp: boolean): BotDriverContext {
        return {
            formId: formId.value,
            nonce: options.cspNonce ?? null,
            locale,
            colorScheme: detectColorScheme(),
            onStatus(nextStatus: BotClientStatus): void {
                setDetectorStatus(detectorName, nextStatus);
            },
            onToken(token: string | null): void {
                if (disposed) {
                    return;
                }
                if (isStepUp) {
                    stepUpToken = token;
                    if (token && challengeRequired.value) {
                        challengeRequired.value = false;
                        status.value = 'verified';
                        if (stepUpDescriptor.value?.autoResubmit !== false) {
                            announce('Verification complete. Submitting…');
                            void options.onAutoResubmit?.();
                        } else {
                            announce('Verification complete.');
                        }
                    }
                }
            },
        };
    }

    async function checkConsentGranted(): Promise<boolean> {
        const consentCfg = consent.value;
        if (!consentCfg || !consentCfg.required) {
            consentRequired.value = false;
            return true;
        }

        const adapter = options.consent;
        if (!adapter) {
            consentRequired.value = true;
            return false;
        }

        try {
            const granted = await adapter.granted(consentCfg.category);
            consentGrantedState = granted;
            consentRequired.value = !granted;
            return granted;
        } catch {
            consentGrantedState = false;
            consentRequired.value = true;
            return false;
        }
    }

    function ensureConsentSubscription(): void {
        if (consentUnsubscribe || !options.consent?.subscribe || !consent.value?.required) {
            return;
        }
        consentUnsubscribe = options.consent.subscribe(() => {
            if (disposed) {
                return;
            }
            void checkConsentGranted().then((granted) => {
                if (granted && !disposed) {
                    loadPromise = null;
                    void load();
                }
            });
        });
    }

    function descriptorKey(descriptor: BotDetectorDescriptor): string {
        const siteKey = readStringProp(descriptor, 'siteKey');
        const nonce = readStringProp(descriptor, 'nonce');
        const token = readStringProp(descriptor, 'token');
        return `${descriptor.name}:${descriptor.driver}:${siteKey}:${nonce}:${token}`;
    }

    async function loadSingleDetector(descriptor: BotDetectorDescriptor): Promise<void> {
        const key = descriptorKey(descriptor);
        const existing = driverInstances.get(descriptor.name);
        if (existing && driverFingerprints.get(descriptor.name) === key) {
            return;
        }

        if (existing) {
            existing.destroy?.();
            driverInstances.delete(descriptor.name);
            mountedWidgets.delete(descriptor.name);
        }

        const driver = await resolveDriverFn(descriptor.driver);
        if (disposed) {
            driver.destroy?.();
            return;
        }

        driverInstances.set(descriptor.name, driver);
        driverFingerprints.set(descriptor.name, key);

        if (descriptor.driver === 'honeypot' && isHoneypotDriverInstance(driver)) {
            const currentVal = honeypotValues.value[descriptor.name] ?? '';
            driver.setValue(currentVal);
        }

        await driver.load(descriptor, createDriverContext(descriptor.name, false));
        if (!disposed) {
            loadedDrivers.add(driver);
        }

        const pendingEl = pendingWidgetEls.get(descriptor.name);
        if (pendingEl && typeof driver.render === 'function' && !disposed) {
            const mounted = mountedWidgets.get(descriptor.name);
            if (!mounted || mounted.driver !== driver || mounted.el !== pendingEl) {
                mountedWidgets.set(descriptor.name, { driver, el: pendingEl });
                try {
                    await driver.render(pendingEl);
                } catch (err) {
                    if (
                        mountedWidgets.get(descriptor.name)?.driver === driver &&
                        mountedWidgets.get(descriptor.name)?.el === pendingEl
                    ) {
                        mountedWidgets.delete(descriptor.name);
                    }
                    throw err;
                }
            }
        }
    }

    function loadStepUpDriver(): Promise<void> {
        const stepUp = stepUpDescriptor.value;
        if (!stepUp || disposed) {
            return Promise.resolve();
        }
        if (stepUpLoadPromise) {
            return stepUpLoadPromise;
        }
        if (stepUpDriver && loadedDrivers.has(stepUpDriver)) {
            return Promise.resolve();
        }

        const task = (async (): Promise<void> => {
            if (!isLocalDriver(stepUp.driver) && consent.value?.required) {
                const allowed =
                    consentGrantedState === true || (await checkConsentGranted());
                if (!allowed || disposed) {
                    if (!disposed) {
                        status.value = 'consent-required';
                    }
                    return;
                }
            }

            const driver = await resolveDriverFn(stepUp.driver);
            if (disposed) {
                driver.destroy?.();
                return;
            }
            stepUpDriver = driver;
            await driver.load(stepUp, createDriverContext(stepUp.name, true));
            if (!disposed) {
                loadedDrivers.add(driver);
            }

            const pendingEl = pendingWidgetEls.get(stepUp.name);
            if (pendingEl && typeof driver.render === 'function' && !disposed) {
                const mounted = mountedWidgets.get(stepUp.name);
                if (!mounted || mounted.driver !== driver || mounted.el !== pendingEl) {
                    mountedWidgets.set(stepUp.name, { driver, el: pendingEl });
                    try {
                        await driver.render(pendingEl);
                    } catch (err) {
                        if (
                            mountedWidgets.get(stepUp.name)?.driver === driver &&
                            mountedWidgets.get(stepUp.name)?.el === pendingEl
                        ) {
                            mountedWidgets.delete(stepUp.name);
                        }
                        throw err;
                    }
                }
            }
        })().finally(() => {
            stepUpLoadPromise = null;
        });

        stepUpLoadPromise = task;
        return task;
    }

    function loadInternal(skipConsentCheck: boolean): Promise<void> {
        if (disposed || !enabled.value) {
            return Promise.resolve();
        }
        if (loadPromise) {
            return loadPromise;
        }

        ensureConsentSubscription();
        const cfg = botConfig.value;
        if (!cfg) {
            return Promise.resolve();
        }

        const timeoutMs = cfg.clientTimeoutMs > 0 ? cfg.clientTimeoutMs : DEFAULT_CLIENT_TIMEOUT_MS;
        const task = (async (): Promise<void> => {
            const hasRemote = cfg.detectors.some((d) => !isLocalDriver(d.driver));
            const remoteAllowed =
                !hasRemote ||
                (skipConsentCheck && consentGrantedState === true) ||
                (await checkConsentGranted());

            if (!remoteAllowed) {
                status.value = 'consent-required';
            } else {
                status.value = 'loading';
            }

            const targets = cfg.detectors.filter((d) => isLocalDriver(d.driver) || remoteAllowed);
            await Promise.all(
                targets.map(async (descriptor) => {
                    try {
                        await withTimeout(
                            loadSingleDetector(descriptor),
                            timeoutMs,
                            `load:${descriptor.name}`,
                        );
                    } catch {
                        if (!disposed) {
                            status.value = 'error';
                        }
                    }
                }),
            );

            if (!disposed && remoteAllowed && status.value === 'loading') {
                status.value = 'ready';
            }
        })().finally(() => {
            loadPromise = null;
        });

        loadPromise = task;
        return task;
    }

    function load(): Promise<void> {
        return loadInternal(false);
    }

    async function grantConsent(): Promise<boolean> {
        const consentCfg = consent.value;
        if (!consentCfg || !options.consent) {
            return false;
        }

        try {
            const granted = await options.consent.request(consentCfg.category, consentCfg.provider);
            consentGrantedState = granted;
            consentRequired.value = !granted;
            if (granted) {
                error.value = null;
                errorMessage.value = null;
                loadPromise = null;
                await loadInternal(true);
                if (challengeRequired.value && stepUpDescriptor.value && !stepUpDriver && !disposed) {
                    await loadStepUpDriver();
                }
            } else {
                status.value = 'consent-required';
            }
            return granted;
        } catch {
            consentGrantedState = false;
            consentRequired.value = true;
            return false;
        }
    }

    async function mountWidget(name: string, el: HTMLElement | null): Promise<void> {
        if (el === null) {
            pendingWidgetEls.delete(name);
            mountedWidgets.delete(name);
            return;
        }

        pendingWidgetEls.set(name, el);
        if (stepUpDescriptor.value?.name === name) {
            if (!stepUpDriver || !loadedDrivers.has(stepUpDriver)) {
                if (stepUpLoadPromise) {
                    await stepUpLoadPromise;
                } else if (!stepUpDriver) {
                    await loadStepUpDriver();
                }
                return;
            }
            const mounted = mountedWidgets.get(name);
            if (mounted && mounted.driver === stepUpDriver && mounted.el === el) {
                return;
            }
            if (typeof stepUpDriver.render === 'function' && !disposed) {
                mountedWidgets.set(name, { driver: stepUpDriver, el });
                try {
                    await stepUpDriver.render(el);
                } catch (err) {
                    if (
                        mountedWidgets.get(name)?.driver === stepUpDriver &&
                        mountedWidgets.get(name)?.el === el
                    ) {
                        mountedWidgets.delete(name);
                    }
                    throw err;
                }
            }
            return;
        }

        const existing = driverInstances.get(name);
        if (existing && loadedDrivers.has(existing) && typeof existing.render === 'function') {
            const mounted = mountedWidgets.get(name);
            if (mounted && mounted.driver === existing && mounted.el === el) {
                return;
            }
            mountedWidgets.set(name, { driver: existing, el });
            try {
                await existing.render(el);
            } catch (err) {
                if (
                    mountedWidgets.get(name)?.driver === existing &&
                    mountedWidgets.get(name)?.el === el
                ) {
                    mountedWidgets.delete(name);
                }
                throw err;
            }
        }
    }

    function setHoneypotValue(name: string, nextValue: string): void {
        honeypotValues.value = {
            ...honeypotValues.value,
            [name]: nextValue,
        };
        const driver = driverInstances.get(name);
        if (driver && isHoneypotDriverInstance(driver)) {
            driver.setValue(nextValue);
        }
    }

    async function getPayload(endpoint: BotEndpoint): Promise<BotPayload | null> {
        const cfg = botConfig.value;
        if (!cfg || !enabled.value) {
            return null;
        }

        if (cfg.detectors.some((d) => !isLocalDriver(d.driver)) && consent.value?.required) {
            if (consentGrantedState === null) {
                await checkConsentGranted();
            }
        }

        await load();

        const timeoutMs = cfg.clientTimeoutMs > 0 ? cfg.clientTimeoutMs : DEFAULT_CLIENT_TIMEOUT_MS;
        const previousStatus = status.value;
        if (!challengeRequired.value) {
            status.value = 'executing';
        }

        const collected: Record<string, BotDetectorPayload> = {};
        for (const descriptor of cfg.detectors) {
            if (!isLocalDriver(descriptor.driver) && consent.value?.required && !consentGrantedState) {
                collected[descriptor.name] = {
                    driver: descriptor.driver,
                    token: null,
                    error: 'consent_denied',
                };
                continue;
            }

            const driver = driverInstances.get(descriptor.name);
            if (!driver) {
                collected[descriptor.name] = {
                    driver: descriptor.driver,
                    token: null,
                    error: 'script_blocked',
                };
                continue;
            }

            try {
                collected[descriptor.name] = await withTimeout(
                    driver.payload(endpoint),
                    timeoutMs,
                    `payload:${descriptor.name}`,
                );
            } catch {
                collected[descriptor.name] = {
                    driver: descriptor.driver,
                    token: null,
                    error: 'timeout',
                };
            }
        }

        let stepUpPayload: (BotDetectorPayload & { name: string }) | undefined;
        const stepUp = cfg.stepUp;
        if (stepUp && (stepUpToken !== null || (challengeRequired.value && stepUpDriver))) {
            if (stepUpToken !== null) {
                stepUpPayload = {
                    name: stepUp.name,
                    driver: stepUp.driver,
                    token: stepUpToken,
                };
            } else if (stepUpDriver) {
                try {
                    const result = await withTimeout(
                        stepUpDriver.payload(endpoint),
                        timeoutMs,
                        `stepUp:${stepUp.name}`,
                    );
                    stepUpPayload = {
                        ...result,
                        name: stepUp.name,
                    };
                } catch {
                    stepUpPayload = {
                        name: stepUp.name,
                        driver: stepUp.driver,
                        token: null,
                        error: 'timeout',
                    };
                }
            }
        }

        if (!disposed && !challengeRequired.value) {
            status.value = previousStatus === 'consent-required' ? 'consent-required' : 'ready';
        }

        return {
            v: 1,
            detectors: collected,
            ...(stepUpPayload ? { stepUp: stepUpPayload } : {}),
        };
    }

    async function handleError(
        code: BotFormErrorCode,
        details: BotErrorDetails = {},
    ): Promise<'retry' | 'challenge' | 'fail'> {
        if (code === 'bot_check_failed' && details.reason === 'token_expired') {
            const hasVisibleWidget = detectors.value.some(isVisibleInteractiveDescriptor);
            for (const driver of driverInstances.values()) {
                driver.reset?.();
            }
            if (!hasVisibleWidget && !autoRetriedExpired) {
                autoRetriedExpired = true;
                error.value = null;
                errorMessage.value = null;
                return 'retry';
            }

            error.value = code;
            errorMessage.value = details.message ?? defaultErrorMessage(code, details.reason);
            status.value = 'expired';
            return 'fail';
        }

        if (code === 'bot_challenge_required') {
            if (stepUpDescriptor.value) {
                challengeRequired.value = true;
                error.value = null;
                errorMessage.value = null;
                stepUpToken = null;
                status.value = 'challenge';
                options.onChallenge?.({
                    formId: formId.value,
                    detector: stepUpDescriptor.value.name,
                });
                announce(details.message ?? defaultErrorMessage(code));
                if (stepUpDriver) {
                    stepUpDriver.reset?.();
                } else {
                    void loadStepUpDriver();
                }
                return 'challenge';
            }
        }

        error.value = code;
        errorMessage.value = details.message ?? defaultErrorMessage(code, details.reason);
        status.value = 'error';
        options.onBlocked?.({ formId: formId.value, code });
        return 'fail';
    }

    function clearanceCacheKey(tokenOverride?: string): string {
        return `${formId.value}:${tokenOverride ?? contextToken.value}`;
    }

    function clearClearance(): void {
        clearanceCacheByFormId.delete(clearanceCacheKey());
    }

    function getClearance(): Promise<string> {
        const cfg = botConfig.value;
        if (!cfg || !enabled.value) {
            return Promise.resolve('');
        }

        const cacheKey = clearanceCacheKey();
        const cached = clearanceCacheByFormId.get(cacheKey);
        if (cached && cached.expiresAtMs - CLEARANCE_EXPIRY_BUFFER_MS > getNow()) {
            return Promise.resolve(cached.clearance);
        }

        if (inFlightClearance && inFlightClearanceKey === cacheKey) {
            return inFlightClearance;
        }

        const verifyEndpoint = sanitizeSameOriginUrl(cfg.verifyEndpoint);
        if (!verifyEndpoint) {
            return Promise.reject(new Error('Bot verification endpoint is missing or unsafe.'));
        }

        const task = (async (): Promise<string> => {
            const payload = await getPayload('verify');
            const token = contextToken.value;
            const requestHeaders: Record<string, string> = {
                [FORM_BUILDER_HEADER]: '1',
                ...(token ? { [CONTEXT_TOKEN_HEADER]: token } : {}),
            };

            const body: Record<string, unknown> = {
                ...(token ? { contextToken: token } : {}),
                ...(payload ? { _fb_bot: payload } : {}),
            };

            const customFetch = options.fetchImpl;
            const rawResponse = customFetch
                ? await (async (): Promise<ClearanceResponseBody> => {
                      const res = await customFetch(verifyEndpoint, {
                          method: 'POST',
                          headers: {
                              Accept: 'application/json',
                              'Content-Type': 'application/json',
                              'X-Requested-With': 'XMLHttpRequest',
                              ...getCsrfHeaders(),
                              ...requestHeaders,
                          },
                          credentials: 'same-origin',
                          body: JSON.stringify(body),
                      });
                      const json: unknown = await res.json().catch(() => null);
                      if (!res.ok) {
                          const record =
                              typeof json === 'object' && json !== null
                                  ? (json as Record<string, unknown>)
                                  : null;
                          const message =
                              typeof record?.message === 'string'
                                  ? record.message
                                  : `Bot verification failed with status ${res.status}.`;
                          const errCode =
                              typeof record?.code === 'string' ? record.code : null;
                          throw new FormHttpError(message, res.status, errCode, json);
                      }
                      return typeof json === 'object' && json !== null
                          ? (json as ClearanceResponseBody)
                          : {};
                  })()
                : await formFetch<ClearanceResponseBody>(verifyEndpoint, {
                      method: 'POST',
                      body,
                      contextToken: token,
                      headers: requestHeaders,
                  });

            const clearance =
                typeof rawResponse.clearance === 'string' ? rawResponse.clearance : '';
            if (!clearance) {
                throw new Error('Bot verification response did not include a clearance token.');
            }

            const scopes = Array.isArray(rawResponse.scopes)
                ? rawResponse.scopes.filter((s): s is string => typeof s === 'string')
                : [];
            const expiresAtMs = parseClearanceExpiry(rawResponse.expiresAt, getNow());

            if (clearanceCacheKey() === cacheKey) {
                clearanceCacheByFormId.set(cacheKey, { clearance, expiresAtMs, scopes });
            }
            return clearance;
        })().finally(() => {
            if (inFlightClearanceKey === cacheKey) {
                inFlightClearance = null;
                inFlightClearanceKey = null;
            }
        });

        inFlightClearance = task;
        inFlightClearanceKey = cacheKey;
        return task;
    }

    function endpointMode(endpoint: BotEndpoint): BotProtectionMode {
        const cfg = botConfig.value;
        if (!cfg || !enabled.value) {
            return 'off';
        }
        return cfg.endpoints[endpoint] ?? 'off';
    }

    async function fetchWithClearance<T = unknown>(
        url: string,
        endpoint: BotEndpoint,
        fetchOptions: FormFetchOptions = {},
    ): Promise<T> {
        const mode = endpointMode(endpoint);
        if (mode !== 'clearance') {
            return await formFetch<T>(url, fetchOptions);
        }

        const execute = async (clearance: string): Promise<T> => {
            const headers: Record<string, string> = {
                [FORM_BUILDER_HEADER]: '1',
                ...(fetchOptions.headers ?? {}),
                [BOT_CLEARANCE_HEADER]: clearance,
            };
            return await formFetch<T>(url, {
                ...fetchOptions,
                botClearance: clearance,
                headers,
            });
        };

        const initialClearance = await getClearance();
        try {
            return await execute(initialClearance);
        } catch (err) {
            if (isAbortError(err)) {
                throw err;
            }
            if (err instanceof FormHttpError && err.status === 428) {
                clearClearance();
                const freshClearance = await getClearance();
                return await execute(freshClearance);
            }
            throw err;
        }
    }

    function reset(): void {
        challengeRequired.value = false;
        error.value = null;
        errorMessage.value = null;
        liveAnnouncement.value = '';
        autoRetriedExpired = false;
        stepUpToken = null;
        for (const driver of driverInstances.values()) {
            driver.reset?.();
        }
        stepUpDriver?.reset?.();
        if (enabled.value) {
            status.value = consentRequired.value ? 'consent-required' : 'ready';
        } else {
            status.value = 'idle';
        }
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        consentUnsubscribe?.();
        consentUnsubscribe = null;
        pendingWidgetEls.clear();
        mountedWidgets.clear();
        for (const driver of driverInstances.values()) {
            driver.destroy?.();
        }
        driverInstances.clear();
        driverFingerprints.clear();
        stepUpDriver?.destroy?.();
        stepUpDriver = null;
        stepUpLoadPromise = null;
        inFlightClearance = null;
        inFlightClearanceKey = null;
        loadPromise = null;
    }

    watch(
        contextToken,
        (next, prev) => {
            if (prev !== undefined && next !== prev) {
                clearanceCacheByFormId.delete(clearanceCacheKey(prev));
                clearanceCacheByFormId.delete(clearanceCacheKey(next));
            }
        },
    );

    watch(
        () => buildDescriptorFingerprint(botConfig.value),
        (nextFp, prevFp) => {
            if (prevFp !== undefined && nextFp !== prevFp && !disposed) {
                loadPromise = null;
                if (enabled.value) {
                    const activeNames = new Set(detectors.value.map((d) => d.name));
                    for (const [name, driver] of driverInstances.entries()) {
                        if (!activeNames.has(name)) {
                            driver.destroy?.();
                            driverInstances.delete(name);
                            driverFingerprints.delete(name);
                            mountedWidgets.delete(name);
                        }
                    }
                    void load();
                } else {
                    for (const driver of driverInstances.values()) {
                        driver.destroy?.();
                    }
                    driverInstances.clear();
                    driverFingerprints.clear();
                    mountedWidgets.clear();
                    stepUpDriver?.destroy?.();
                    stepUpDriver = null;
                    status.value = 'idle';
                }
            }
        },
    );

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        formId,
        status: readonly(status),
        enabled,
        loadMode,
        challengeRequired: readonly(challengeRequired),
        consentRequired: readonly(consentRequired),
        error: readonly(error),
        errorMessage: readonly(errorMessage),
        liveAnnouncement: readonly(liveAnnouncement),
        disclosure,
        consent,
        detectors,
        stepUpDescriptor,
        honeypotValues: readonly(honeypotValues),
        endpointMode,
        load,
        getPayload,
        handleError,
        getClearance,
        clearClearance,
        fetchWithClearance,
        grantConsent,
        mountWidget,
        setHoneypotValue,
        reset,
        dispose,
    };
}
