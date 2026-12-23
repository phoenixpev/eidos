import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { evaluateFormula } from '../../engine/evaluateFormula';
import { FormHttpError, formFetch, isAbortError } from '../../engine/http';
import { isPlainObject } from '../../engine/path';
import type {
    PaymentConfig,
    PaymentFieldValue,
    PaymentIntentResponse,
    PaymentQuoteResponse,
    PaymentUiState,
} from '../../types/fields-additional';

export interface StripeErrorLike {
    message?: string;
    code?: string;
    type?: string;
}

export interface StripePaymentElementLike {
    mount: (domElement: HTMLElement | string) => void;
    focus: () => void;
    unmount?: () => void;
    destroy?: () => void;
}

export interface StripeElementsLike {
    create: (type: 'payment', options?: Record<string, unknown>) => StripePaymentElementLike;
    submit: () => Promise<{ error?: StripeErrorLike }>;
    update: (options: { amount?: number; currency?: string }) => void;
}

export interface StripePaymentIntentLike {
    id: string;
    status: string;
}

export interface StripeInstanceLike {
    elements: (options: Record<string, unknown>) => StripeElementsLike;
    confirmPayment: (options: {
        elements: StripeElementsLike;
        clientSecret: string;
        confirmParams?: { return_url?: string };
        redirect?: 'always' | 'if_required';
    }) => Promise<{ error?: StripeErrorLike; paymentIntent?: StripePaymentIntentLike }>;
}

export type StripeLoadFn = (
    publishableKey: string,
    options?: { stripeAccount?: string },
) => Promise<StripeInstanceLike | null>;

export type PaymentSubmitInterceptor = (ctx?: unknown) => Promise<void | 'abort'>;

export type RegisterSubmitInterceptorFn = (
    key: string,
    fn: PaymentSubmitInterceptor,
) => (() => void) | void;

export interface UsePaymentFieldOptions {
    fieldPath?: string;
    config?: MaybeRefOrGetter<PaymentConfig | undefined>;
    modelValue?: MaybeRefOrGetter<PaymentFieldValue | undefined>;
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    draftId?: MaybeRefOrGetter<string | null | undefined>;
    locale?: MaybeRefOrGetter<string | undefined>;
    allowProcessing?: MaybeRefOrGetter<boolean | undefined>;
    loadStripeFn?: StripeLoadFn;
    fetchImpl?: typeof fetch;
    getBotClearance?: () => Promise<string | null | undefined>;
    getValues?: () => Record<string, unknown>;
    validateBeforePayment?: () => Promise<boolean>;
    onValidationErrors?: (errors: Record<string, string[]>) => void;
    onUpdateModelValue?: (value: PaymentFieldValue) => void;
    registerSubmitInterceptor?: RegisterSubmitInterceptorFn;
}

export interface UsePaymentFieldReturn {
    status: Readonly<Ref<PaymentUiState>>;
    amountPreview: Readonly<Ref<number | null>>;
    amountQuoted: Readonly<Ref<number | null>>;
    currency: Readonly<Ref<string>>;
    formattedAmount: ComputedRef<string>;
    payButtonLabel: ComputedRef<string>;
    error: Readonly<Ref<string | null>>;
    announcement: Readonly<Ref<string>>;
    isSubmitDisabled: ComputedRef<boolean>;
    returnPaymentId: Readonly<Ref<string | null>>;
    returnError: Readonly<Ref<string | null>>;
    mountElement: (el: HTMLElement | null) => Promise<void>;
    refreshQuote: () => Promise<PaymentQuoteResponse | null>;
    prepare: () => Promise<'ready' | 'not_required' | 'failed'>;
    focusElement: () => void;
    dispose: () => void;
}

export function formatMinorAmount(
    amountMinor: number | null,
    currency: string,
    exponent = 2,
    locale?: string,
): string {
    if (amountMinor === null || !Number.isFinite(amountMinor)) {
        return '';
    }
    const factor = 10 ** Math.max(0, Math.min(4, Math.floor(exponent)));
    const major = amountMinor / factor;
    const upperCurrency = currency.trim().toUpperCase();
    try {
        return new Intl.NumberFormat(locale ? [locale] : undefined, {
            style: 'currency',
            currency: upperCurrency,
            minimumFractionDigits: Math.max(0, exponent),
            maximumFractionDigits: Math.max(0, exponent),
        }).format(major);
    } catch {
        return `${upperCurrency} ${major.toFixed(Math.max(0, exponent))}`;
    }
}

const stripeLoaderCache = new Map<string, Promise<StripeInstanceLike | null>>();

async function defaultLoadStripe(
    publishableKey: string,
    options?: { stripeAccount?: string },
): Promise<StripeInstanceLike | null> {
    if (!publishableKey) {
        return null;
    }
    const cacheKey = `${publishableKey}|${options?.stripeAccount ?? ''}`;
    const cached = stripeLoaderCache.get(cacheKey);
    if (cached) {
        return cached;
    }
    const task = (async (): Promise<StripeInstanceLike | null> => {
        try {
            const moduleName = ['@stripe', 'stripe-js'].join('/');
            const loaded: unknown = await import(/* @vite-ignore */ moduleName);
            if (typeof loaded !== 'object' || loaded === null) {
                return null;
            }
            const fn = Reflect.get(loaded, 'loadStripe');
            if (typeof fn !== 'function') {
                return null;
            }
            const instance: unknown = await (fn as StripeLoadFn)(publishableKey, options);
            return typeof instance === 'object' && instance !== null
                ? (instance as StripeInstanceLike)
                : null;
        } catch {
            return null;
        }
    })();
    const cachedTask = task.then((instance) => {
        if (instance === null && stripeLoaderCache.get(cacheKey) === cachedTask) {
            stripeLoaderCache.delete(cacheKey);
        }
        return instance;
    });
    stripeLoaderCache.set(cacheKey, cachedTask);
    return cachedTask;
}

function readStripeAppearanceVariables(): Record<string, string> {
    if (typeof window === 'undefined' || typeof document === 'undefined') {
        return {};
    }
    const style = window.getComputedStyle(document.documentElement);
    const vars: Record<string, string> = {};

    const toStandardColor = (raw: string): string | null => {
        const trimmed = raw.trim();
        if (!trimmed) {
            return null;
        }
        if (/^#[0-9a-fA-F]{3,8}$/.test(trimmed) || /^rgba?\(/i.test(trimmed)) {
            return trimmed;
        }
        if (typeof document.createElement === 'function') {
            try {
                const canvas = document.createElement('canvas');
                const ctx = canvas.getContext('2d');
                if (ctx) {
                    ctx.fillStyle = trimmed;
                    if (ctx.fillStyle) {
                        return ctx.fillStyle;
                    }
                }
            } catch {
                // Ignore unsupported canvas environments
            }
        }
        return null;
    };

    const primary = toStandardColor(style.getPropertyValue('--color-fb-primary'));
    if (primary) {
        vars.colorPrimary = primary;
    }
    const danger = toStandardColor(style.getPropertyValue('--color-fb-danger'));
    if (danger) {
        vars.colorDanger = danger;
    }
    const radius = style.getPropertyValue('--radius-fb-input').trim();
    if (radius) {
        vars.borderRadius = radius;
    }
    const fontFamily = style.getPropertyValue('font-family').trim();
    if (fontFamily) {
        vars.fontFamily = fontFamily;
    }
    return vars;
}

interface PaymentStatusEventMeta {
    paymentId?: string | null;
    amount?: number | null;
    currency?: string | null;
}

function emitPaymentStatusEvent(
    runtime: ReturnType<typeof useOptionalFormRuntime>,
    fieldPath: string | undefined,
    status: PaymentUiState,
    meta?: PaymentStatusEventMeta,
): void {
    if (!runtime || !fieldPath || typeof runtime.emitEvent !== 'function') {
        return;
    }
    runtime.emitEvent('payment-status', {
        path: fieldPath,
        status,
        ...(meta?.paymentId !== undefined ? { paymentId: meta.paymentId } : {}),
        ...(meta?.amount !== undefined ? { amount: meta.amount } : {}),
        ...(meta?.currency !== undefined ? { currency: meta.currency } : {}),
    });
}

function hasSettledPaymentValue(
    value: unknown,
): value is { paymentId: string; intentId: string } {
    return (
        isPlainObject(value) &&
        typeof value.paymentId === 'string' &&
        value.paymentId.trim().length > 0 &&
        typeof value.intentId === 'string' &&
        value.intentId.trim().length > 0
    );
}

function buildReturnToPath(): string | undefined {
    if (typeof window === 'undefined' || !window.location) {
        return undefined;
    }
    const pathname = window.location.pathname || '/';
    const params = new URLSearchParams(window.location.search ?? '');
    params.delete('fb_payment');
    params.delete('fb_payment_error');
    const query = params.toString();
    const path = query.length > 0 ? `${pathname}?${query}` : pathname;
    return path.startsWith('/') && !path.startsWith('//') && path.length <= 2048
        ? path
        : undefined;
}

function getRuntimeInterceptorHook(runtime: object | null): RegisterSubmitInterceptorFn | null {
    if (!runtime) {
        return null;
    }
    const hook = Reflect.get(runtime, 'registerSubmitInterceptor');
    return typeof hook === 'function' ? (hook as RegisterSubmitInterceptorFn).bind(runtime) : null;
}

function extractValidationErrors(payload: unknown): Record<string, string[]> | null {
    if (!isPlainObject(payload)) {
        return null;
    }
    const rawErrors = payload.errors;
    if (!isPlainObject(rawErrors)) {
        return null;
    }
    const out: Record<string, string[]> = {};
    for (const [key, value] of Object.entries(rawErrors)) {
        if (Array.isArray(value)) {
            out[key] = value.filter((item): item is string => typeof item === 'string');
        } else if (typeof value === 'string') {
            out[key] = [value];
        }
    }
    return Object.keys(out).length > 0 ? out : null;
}

export function usePaymentField(
    fieldPathOrOptions: string | UsePaymentFieldOptions,
    extraOptions?: Omit<UsePaymentFieldOptions, 'fieldPath'>,
): UsePaymentFieldReturn {
    const options: UsePaymentFieldOptions =
        typeof fieldPathOrOptions === 'string'
            ? { fieldPath: fieldPathOrOptions, ...(extraOptions ?? {}) }
            : fieldPathOrOptions;

    const runtime = useOptionalFormRuntime();

    const status = shallowRef<PaymentUiState>('loading');
    const amountPreview = shallowRef<number | null>(null);
    const amountQuoted = shallowRef<number | null>(null);
    const currency = shallowRef<string>(toValue(options.config)?.currency ?? 'gbp');
    const error = shallowRef<string | null>(null);
    const announcement = shallowRef('');
    const returnPaymentId = shallowRef<string | null>(null);
    const returnError = shallowRef<string | null>(null);

    let stripeInstance: StripeInstanceLike | null = null;
    let elementsInstance: StripeElementsLike | null = null;
    let paymentElement: StripePaymentElementLike | null = null;
    let quoteAbort: AbortController | null = null;
    let intentAbort: AbortController | null = null;
    let unregisterInterceptor: (() => void) | null = null;
    let mountSeq = 0;
    let disposed = false;

    const resolvedConfig = computed<PaymentConfig | undefined>(() => toValue(options.config));
    const resolvedExponent = computed<number>(() => resolvedConfig.value?.amount.exponent ?? 2);
    const effectiveMinorAmount = computed<number | null>(
        () => amountQuoted.value ?? amountPreview.value,
    );
    const formattedAmount = computed<string>(() =>
        formatMinorAmount(
            effectiveMinorAmount.value,
            currency.value,
            resolvedExponent.value,
            toValue(options.locale) ?? resolvedConfig.value?.client.locale,
        ),
    );
    const payButtonLabel = computed<string>(() =>
        formattedAmount.value ? `Pay ${formattedAmount.value}` : 'Pay',
    );
    const isSubmitDisabled = computed<boolean>(
        () => status.value === 'processing' || status.value === 'requires_action',
    );

    function setStatus(
        next: PaymentUiState,
        message?: string,
        meta?: PaymentStatusEventMeta,
    ): void {
        if (disposed) {
            return;
        }
        status.value = next;
        emitPaymentStatusEvent(runtime, options.fieldPath, next, meta);
        if (message !== undefined) {
            announcement.value = message;
        }
    }

    function resolveContextToken(): string {
        const explicit = toValue(options.contextToken);
        if (typeof explicit === 'string' && explicit.length > 0) {
            return explicit;
        }
        return runtime?.contextToken.value ?? '';
    }

    function readValues(): Record<string, unknown> {
        if (options.getValues) {
            return options.getValues();
        }
        if (runtime) {
            return { ...runtime.values };
        }
        return {};
    }

    function writeFieldValue(next: PaymentFieldValue): void {
        if (options.onUpdateModelValue) {
            options.onUpdateModelValue(next);
            return;
        }
        if (runtime && options.fieldPath) {
            runtime.setValue(options.fieldPath, next);
        }
    }

    function computeFormulaPreview(): number | null {
        const cfg = resolvedConfig.value;
        if (!cfg?.amount.formula) {
            return null;
        }
        try {
            const major = evaluateFormula(cfg.amount.formula, readValues(), {
                variables: runtime?.computedVariables.value,
            });
            const numeric = Number(major);
            if (!Number.isFinite(numeric) || numeric < 0) {
                return null;
            }
            const factor = 10 ** Math.max(0, cfg.amount.exponent);
            return Math.round(numeric * factor);
        } catch {
            return null;
        }
    }

    async function resolveBotAuth(): Promise<{
        clearance?: string;
        botPayload?: Record<string, unknown>;
    }> {
        if (options.getBotClearance) {
            const clearance = await options.getBotClearance();
            return clearance ? { clearance } : {};
        }
        const bot = runtime?.botDetection;
        if (!bot || !bot.enabled.value) {
            return {};
        }
        const mode = bot.endpointMode('payments');
        if (mode === 'clearance') {
            const clearance = await bot.getClearance();
            return clearance ? { clearance } : {};
        }
        if (mode === 'token') {
            const payload = await bot.getPayload('payments');
            return payload ? { botPayload: { _fb_bot: payload } } : {};
        }
        return {};
    }

    function detectRedirectReturn(): void {
        if (typeof window === 'undefined' || !window.location?.search) {
            return;
        }
        const params = new URLSearchParams(window.location.search);
        const paymentId = params.get('fb_payment');
        const payErr = params.get('fb_payment_error');
        if (payErr) {
            returnError.value =
                payErr === 'mismatch'
                    ? 'Payment verification failed. Please try again.'
                    : 'Your payment could not be confirmed.';
            error.value = returnError.value;
            setStatus('failed', returnError.value);
            return;
        }
        if (paymentId && paymentId.trim().length > 0) {
            returnPaymentId.value = paymentId.trim();
            setStatus('succeeded', 'Payment received. Finish submitting your form.', {
                paymentId: returnPaymentId.value,
            });
        }
    }

    function focusElement(): void {
        paymentElement?.focus();
    }

    async function mountElement(el: HTMLElement | null): Promise<void> {
        const seq = ++mountSeq;
        if (paymentElement) {
            paymentElement.unmount?.();
            paymentElement.destroy?.();
            paymentElement = null;
        }
        elementsInstance = null;
        if (!el) {
            return;
        }

        const cfg = resolvedConfig.value;
        if (!cfg) {
            return;
        }

        currency.value = cfg.currency;
        const preview = computeFormulaPreview();
        if (preview !== null) {
            amountPreview.value = preview;
        }

        const loadFn = options.loadStripeFn ?? defaultLoadStripe;
        const stripe = await loadFn(
            cfg.client.publishableKey,
            cfg.client.stripeAccount ? { stripeAccount: cfg.client.stripeAccount } : undefined,
        );
        if (disposed || seq !== mountSeq || !el.isConnected) {
            return;
        }
        if (!stripe) {
            error.value = 'Payment form could not be loaded.';
            setStatus('failed', error.value);
            return;
        }

        stripeInstance = stripe;
        const initialAmount = Math.max(0, effectiveMinorAmount.value ?? 0);
        const elements = stripe.elements({
            mode: 'payment',
            amount: initialAmount,
            currency: cfg.currency.toLowerCase(),
            ...(cfg.client.locale ? { locale: cfg.client.locale } : {}),
            appearance: {
                variables: readStripeAppearanceVariables(),
            },
        });
        elementsInstance = elements;
        const element = elements.create('payment');
        element.mount(el);
        paymentElement = element;

        if (!returnPaymentId.value && !returnError.value) {
            setStatus('ready', undefined, {
                amount: initialAmount,
                currency: cfg.currency,
            });
        }
    }

    async function refreshQuote(): Promise<PaymentQuoteResponse | null> {
        const cfg = resolvedConfig.value;
        if (!cfg?.quoteEndpoint) {
            return null;
        }

        const preview = computeFormulaPreview();
        if (preview !== null) {
            amountPreview.value = preview;
        }

        if (quoteAbort) {
            quoteAbort.abort();
        }
        const controller = new AbortController();
        quoteAbort = controller;

        try {
            const { clearance, botPayload } = await resolveBotAuth();
            if (disposed) {
                return null;
            }
            const contextToken = resolveContextToken();
            const response = await formFetch<PaymentQuoteResponse>(cfg.quoteEndpoint, {
                method: 'POST',
                contextToken,
                botClearance: clearance,
                body: {
                    contextToken,
                    values: readValues(),
                    ...(botPayload ?? {}),
                },
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });
            if (disposed) {
                return null;
            }
            amountQuoted.value = response.amount;
            currency.value = response.currency;
            if (!response.required || response.amount === 0) {
                writeFieldValue({ status: 'not_required' });
                setStatus('not_required');
            } else {
                elementsInstance?.update({
                    amount: response.amount,
                    currency: response.currency.toLowerCase(),
                });
            }
            return response;
        } catch (err: unknown) {
            if (!isAbortError(err)) {
                return null;
            }
            return null;
        } finally {
            if (quoteAbort === controller) {
                quoteAbort = null;
            }
        }
    }

    function isAcceptedStatus(intentStatus: string): boolean {
        const cfg = resolvedConfig.value;
        if (intentStatus === 'succeeded') {
            return true;
        }
        if (intentStatus === 'requires_capture' && cfg?.captureLater) {
            return true;
        }
        if (intentStatus === 'processing' && toValue(options.allowProcessing)) {
            return true;
        }
        return false;
    }

    async function prepare(): Promise<'ready' | 'not_required' | 'failed'> {
        if (disposed || status.value === 'processing' || status.value === 'requires_action') {
            return 'failed';
        }
        const cfg = resolvedConfig.value;
        if (!cfg) {
            return 'failed';
        }
        error.value = null;

        // 1. Full Precognition validation (excluding the payment field itself)
        if (options.validateBeforePayment) {
            const ok = await options.validateBeforePayment();
            if (disposed || !ok) {
                return 'failed';
            }
        } else if (runtime && options.fieldPath) {
            const paths = Object.keys(readValues()).filter((p) => p !== options.fieldPath);
            if (paths.length > 0) {
                const ok = await runtime.validateFields(paths);
                if (disposed || !ok) {
                    return 'failed';
                }
            }
        }

        // 2. elements.submit()
        setStatus('processing', 'Processing payment…');
        if (elementsInstance) {
            const submitRes = await elementsInstance.submit();
            if (disposed) {
                return 'failed';
            }
            if (submitRes.error) {
                error.value = submitRes.error.message ?? 'Please check your payment details.';
                setStatus('failed', `Payment failed: ${error.value}`);
                focusElement();
                return 'failed';
            }
        }

        // 3. POST /intent (server recomputes authoritative amount)
        if (intentAbort) {
            intentAbort.abort();
        }
        const controller = new AbortController();
        intentAbort = controller;

        let intentResp: PaymentIntentResponse;
        try {
            const { clearance, botPayload } = await resolveBotAuth();
            if (disposed) {
                return 'failed';
            }
            const contextToken = resolveContextToken();
            const draftId = toValue(options.draftId) ?? runtime?.activeDraftId.value ?? undefined;
            const returnTo = cfg.allowRedirects ? buildReturnToPath() : undefined;
            intentResp = await formFetch<PaymentIntentResponse>(cfg.intentEndpoint, {
                method: 'POST',
                contextToken,
                botClearance: clearance,
                body: {
                    contextToken,
                    values: readValues(),
                    ...(draftId ? { draftId } : {}),
                    ...(returnTo ? { returnTo } : {}),
                    ...(botPayload ?? {}),
                },
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });
            if (disposed) {
                return 'failed';
            }
        } catch (err: unknown) {
            if (isAbortError(err)) {
                setStatus('ready');
                return 'failed';
            }
            if (err instanceof FormHttpError) {
                if (err.status === 422) {
                    const bag = extractValidationErrors(err.payload);
                    if (bag) {
                        options.onValidationErrors?.(bag);
                        runtime?.setErrors(bag);
                    }
                    setStatus('ready');
                    return 'failed';
                }
                if (err.status === 502 || err.code === 'payment_gateway_error') {
                    error.value = 'Payments are temporarily unavailable. Your answers are saved.';
                } else if (err.status === 423 || err.code === 'payment_in_progress') {
                    error.value = 'Payment is already in progress. Please wait a moment.';
                } else if (err.status === 409 || err.code === 'payment_already_consumed') {
                    error.value = 'This payment has already been used.';
                } else {
                    error.value = err.message || 'Could not start payment.';
                }
            } else {
                error.value = 'Payments are temporarily unavailable. Your answers are saved.';
            }
            setStatus('failed', `Payment failed: ${error.value}`);
            focusElement();
            return 'failed';
        } finally {
            if (intentAbort === controller) {
                intentAbort = null;
            }
        }

        if (intentResp.required === false) {
            amountQuoted.value = 0;
            writeFieldValue({ status: 'not_required' });
            setStatus('not_required', 'No payment required.');
            return 'not_required';
        }

        // 4. Sync updated server amount into Payment Element when changed
        const previousMinor = effectiveMinorAmount.value;
        amountQuoted.value = intentResp.amount;
        currency.value = intentResp.currency;
        if (previousMinor !== null && previousMinor !== intentResp.amount) {
            elementsInstance?.update({
                amount: intentResp.amount,
                currency: intentResp.currency.toLowerCase(),
            });
            const updatedLabel = formatMinorAmount(
                intentResp.amount,
                intentResp.currency,
                resolvedExponent.value,
                toValue(options.locale) ?? cfg.client.locale,
            );
            announcement.value = `Total updated to ${updatedLabel}`;
        }

        // Reuse already-settled attempt without re-confirming
        if (isAcceptedStatus(intentResp.status)) {
            const resolvedIntentId =
                typeof intentResp.intentId === 'string' && intentResp.intentId.length > 0
                    ? intentResp.intentId
                    : intentResp.paymentId;
            writeFieldValue({
                paymentId: intentResp.paymentId,
                intentId: resolvedIntentId,
            });
            setStatus(
                'succeeded',
                intentResp.status === 'requires_capture' ? 'Payment authorised' : 'Payment received',
                {
                    paymentId: intentResp.paymentId,
                    amount: intentResp.amount,
                    currency: intentResp.currency,
                },
            );
            return 'ready';
        }

        // 5. Confirm payment with Stripe (3DS / SCA runs here)
        if (!stripeInstance || !elementsInstance) {
            error.value = 'Payment form is not ready yet.';
            setStatus('failed', `Payment failed: ${error.value}`);
            return 'failed';
        }

        setStatus('requires_action', undefined, {
            paymentId: intentResp.paymentId,
            amount: intentResp.amount,
            currency: intentResp.currency,
        });
        const confirmReturnUrl = intentResp.returnUrl ?? cfg.returnUrl;
        const confirmRes = await stripeInstance.confirmPayment({
            elements: elementsInstance,
            clientSecret: intentResp.clientSecret,
            confirmParams: confirmReturnUrl ? { return_url: confirmReturnUrl } : {},
            redirect: cfg.allowRedirects ? 'always' : 'if_required',
        });
        if (disposed) {
            return 'failed';
        }

        // 6. Handle error -> focus Payment Element
        if (confirmRes.error) {
            error.value = confirmRes.error.message ?? 'Your payment was not completed.';
            setStatus('failed', `Payment failed: ${error.value}`, {
                paymentId: intentResp.paymentId,
                amount: intentResp.amount,
                currency: intentResp.currency,
            });
            focusElement();
            return 'failed';
        }

        // 7. Handle success -> store { paymentId, intentId } and let form submit proceed
        const intent = confirmRes.paymentIntent;
        if (intent && isAcceptedStatus(intent.status)) {
            writeFieldValue({
                paymentId: intentResp.paymentId,
                intentId: intent.id,
            });
            setStatus(
                'succeeded',
                intent.status === 'requires_capture' ? 'Payment authorised' : 'Payment received',
                {
                    paymentId: intentResp.paymentId,
                    amount: intentResp.amount,
                    currency: intentResp.currency,
                },
            );
            return 'ready';
        }

        error.value = 'Your payment was not completed. Try again or use a different payment method.';
        setStatus('failed', `Payment failed: ${error.value}`);
        focusElement();
        return 'failed';
    }

    function installInterceptor(): void {
        const key = options.fieldPath ?? 'payment';
        const registerFn = options.registerSubmitInterceptor ?? getRuntimeInterceptorHook(runtime);
        if (!registerFn) {
            return;
        }
        const maybeCleanup = registerFn(key, async () => {
            const currentValue =
                options.modelValue !== undefined
                    ? toValue(options.modelValue)
                    : runtime && options.fieldPath
                      ? runtime.getValue(options.fieldPath)
                      : null;
            if (returnPaymentId.value && hasSettledPaymentValue(currentValue)) {
                return undefined;
            }
            const outcome = await prepare();
            return outcome === 'failed' ? 'abort' : undefined;
        });
        if (typeof maybeCleanup === 'function') {
            unregisterInterceptor = maybeCleanup;
        }
    }

    function dispose(): void {
        disposed = true;
        mountSeq += 1;
        if (quoteAbort) {
            quoteAbort.abort();
            quoteAbort = null;
        }
        if (intentAbort) {
            intentAbort.abort();
            intentAbort = null;
        }
        if (unregisterInterceptor) {
            unregisterInterceptor();
            unregisterInterceptor = null;
        }
        if (paymentElement) {
            paymentElement.unmount?.();
            paymentElement.destroy?.();
            paymentElement = null;
        }
        elementsInstance = null;
        stripeInstance = null;
    }

    detectRedirectReturn();
    installInterceptor();

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        status: readonly(status),
        amountPreview: readonly(amountPreview),
        amountQuoted: readonly(amountQuoted),
        currency: readonly(currency),
        formattedAmount,
        payButtonLabel,
        error: readonly(error),
        announcement: readonly(announcement),
        isSubmitDisabled,
        returnPaymentId: readonly(returnPaymentId),
        returnError: readonly(returnError),
        mountElement,
        refreshQuote,
        prepare,
        focusElement,
        dispose,
    };
}
