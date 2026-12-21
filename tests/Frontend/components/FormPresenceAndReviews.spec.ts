import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, inject, nextTick, ref, type ComputedRef } from 'vue';
import FormModal from '@/components/core/FormModal.vue';
import FormProvider, { FORM_VIEW_MODE_KEY } from '@/components/core/FormProvider.vue';
import {
    FieldReviewBadge,
    FormClosedView,
    FormComparisonView,
    FormPresenceBanner,
    FormRenderer,
    FormView,
    useFormPresence,
    usePartialCapture,
    type EchoLike,
    type EchoPresenceChannelLike,
    type FieldSchema,
    type FormAvailabilityState,
    type FormMode,
    type FormSchema,
    type PresenceWhisperPayload,
    type ReviewCommentItem,
} from '@/index';

interface MockEchoHarness {
    echo: EchoLike;
    join: ReturnType<typeof vi.fn<(channel: string) => EchoPresenceChannelLike>>;
    leave: ReturnType<typeof vi.fn<(channel: string) => void>>;
    whisper: ReturnType<typeof vi.fn<(event: string, data: PresenceWhisperPayload) => void>>;
    emitHere: (users: unknown[]) => void;
    emitJoining: (user: unknown) => void;
    emitLeaving: (user: unknown) => void;
    emitWhisper: (event: string, payload: unknown) => void;
}

function createMockEcho(): MockEchoHarness {
    let hereHandler: ((users: unknown[]) => void) | null = null;
    let joiningHandler: ((user: unknown) => void) | null = null;
    let leavingHandler: ((user: unknown) => void) | null = null;
    const whisperHandlers = new Map<string, (payload: unknown) => void>();

    const whisper = vi.fn<(event: string, data: PresenceWhisperPayload) => void>();

    const channel: EchoPresenceChannelLike = {
        here(cb) {
            hereHandler = cb;
            return channel;
        },
        joining(cb) {
            joiningHandler = cb;
            return channel;
        },
        leaving(cb) {
            leavingHandler = cb;
            return channel;
        },
        listenForWhisper(event, cb) {
            whisperHandlers.set(event, cb);
            return channel;
        },
        whisper(event, data) {
            whisper(event, data);
            return channel;
        },
    };

    const join = vi.fn<(channelName: string) => EchoPresenceChannelLike>(() => channel);
    const leave = vi.fn<(channelName: string) => void>();

    return {
        echo: { join, leave },
        join,
        leave,
        whisper,
        emitHere: (users) => hereHandler?.(users),
        emitJoining: (user) => joiningHandler?.(user),
        emitLeaving: (user) => leavingHandler?.(user),
        emitWhisper: (event, payload) => whisperHandlers.get(event)?.(payload),
    };
}

function installEcho(echo: EchoLike): void {
    Object.defineProperty(globalThis, 'Echo', {
        value: echo,
        writable: true,
        configurable: true,
    });
}

function deleteEcho(): void {
    delete (globalThis as { Echo?: unknown }).Echo;
}

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'email',
        path: 'email',
        label: 'Email',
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
        required: true,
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
        props: {},
        options: [],
        remote: null,
        ...overrides,
    };
}

function makeSchema(mode: FormMode = 'single_page', overrides: Partial<FormSchema> = {}): FormSchema {
    return {
        id: `form-3c-${mode}`,
        version: 1,
        contextToken: 'ctx-3c-token',
        errorBag: `form-3c-${mode}`,
        mode,
        endpoint: { url: '/forms/demo', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: true,
            dirtyGuard: false,
            clearWhenHidden: 'on_submit',
            timezone: 'UTC',
            wizardNavigation: 'free',
            errorDisplay: { strategy: 'first', placement: 'inline' },
            modal: { size: 'lg', side: 'right', hideTitle: false },
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: false,
            endpoint: '',
            debounceMs: 350,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1500,
            endpoint: null,
            ttlHours: 72,
            pendingRestore: null,
        },
        drafts: {
            enabled: false,
            activeDraftId: null,
            endpoint: null,
            availableDrafts: [],
        },
        initialValues: {
            email: 'alice@example.com',
            notes: 'Initial note',
            secret: 'do-not-capture',
        },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [
            makeField({ name: 'email', path: 'email', label: 'Email address' }),
            makeField({ name: 'notes', path: 'notes', label: 'Notes', required: false }),
        ],
        actions: {
            position: 'footer',
            align: 'end',
            items: [
                {
                    type: 'submit',
                    name: 'submit',
                    label: 'Submit',
                    loadingLabel: 'Submitting...',
                    variant: 'primary',
                    icon: null,
                    disabled: false,
                    conditions: { visible: null, disabled: null },
                    confirm: null,
                    url: null,
                    postSubmit: null,
                    preserveFields: [],
                    reloadOnly: [],
                },
            ],
        },
        ...overrides,
    };
}

function makeMultiStepSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    return makeSchema('multi_step', {
        initialValues: {
            email: 'alice@example.com',
            secret: 'top-secret',
            city: 'Austin',
        },
        schema: [
            {
                nodeType: 'container',
                component: 'step',
                name: 'contact',
                path: 'contact',
                label: 'Contact',
                description: null,
                icon: null,
                columnSpan: { default: 12 },
                columnStart: null,
                disabled: false,
                readonly: false,
                conditions: { visible: null, disabled: null, readonly: null },
                props: {},
                children: [
                    makeField({ name: 'email', path: 'email', label: 'Email address' }),
                    makeField({ name: 'secret', path: 'secret', label: 'Secret note', required: false }),
                ],
            },
            {
                nodeType: 'container',
                component: 'step',
                name: 'location',
                path: 'location',
                label: 'Location',
                description: null,
                icon: null,
                columnSpan: { default: 12 },
                columnStart: null,
                disabled: false,
                readonly: false,
                conditions: { visible: null, disabled: null, readonly: null },
                props: {},
                children: [makeField({ name: 'city', path: 'city', label: 'City', required: false })],
            },
        ],
        ...overrides,
    });
}

function makeComment(overrides: Partial<ReviewCommentItem> = {}): ReviewCommentItem {
    return {
        id: 'rev-1',
        fieldPath: 'notes',
        authorName: 'Jordan',
        status: 'changes_requested',
        body: 'Please clarify this note.',
        createdAt: '2026-12-20T12:00:00Z',
        resolvedAt: null,
        ...overrides,
    };
}

function parseFetchCall(mock: ReturnType<typeof vi.fn<typeof fetch>>, index = 0) {
    const call = mock.mock.calls[index];
    expect(call).toBeDefined();
    const [rawUrl, init] = call ?? ['', undefined];
    return {
        url: String(rawUrl),
        method: (init?.method ?? 'GET').toUpperCase(),
        headers: new Headers(init?.headers),
        body: init?.body ? (JSON.parse(String(init.body)) as Record<string, unknown>) : null,
    };
}

describe('Sub-Epic 3C frontend wiring & integration', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        deleteEcho();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('re-exports 3C components and composables from the core entrypoint', () => {
        expect(FormClosedView).toBeDefined();
        expect(FormComparisonView).toBeDefined();
        expect(FormPresenceBanner).toBeDefined();
        expect(FieldReviewBadge).toBeDefined();
        expect(typeof useFormPresence).toBe('function');
        expect(typeof usePartialCapture).toBe('function');
    });

    it('renders FormClosedView instead of the form and submit button for all closed availability states', async () => {
        const fetchMock = vi.fn<typeof fetch>();
        vi.stubGlobal('fetch', fetchMock);
        const harness = createMockEcho();
        installEcho(harness.echo);

        const statuses: Array<{
            status: FormAvailabilityState['status'];
            badge: string;
            title: string;
            closedView: { title: string; message: string } | null;
        }> = [
            {
                status: 'not_yet_open',
                badge: 'Not yet open',
                title: 'This form is not open yet',
                closedView: null,
            },
            {
                status: 'closed',
                badge: 'Closed',
                title: 'Maintenance window',
                closedView: { title: 'Maintenance window', message: 'Check back shortly.' },
            },
            {
                status: 'quota_reached',
                badge: 'Limit reached',
                title: 'Submission limit reached',
                closedView: null,
            },
        ];

        for (const testCase of statuses) {
            const wrapper = track(
                mount(FormRenderer, {
                    props: {
                        schema: makeSchema('single_page', {
                            availability: {
                                open: false,
                                status: testCase.status,
                                opensAt: '2026-12-25T09:00:00Z',
                                closesAt: '2026-12-31T23:59:00Z',
                                remaining: 0,
                                closedView: testCase.closedView,
                            },
                            presence: {
                                enabled: true,
                                channel: 'forms.presence.closed',
                                softLock: true,
                                currentUserId: 1,
                            },
                            telemetry: { enabled: true, endpoint: '/_forms/telemetry' },
                            partialCapture: {
                                enabled: true,
                                endpoint: '/_forms/partial',
                                fields: ['email'],
                                onStepChange: true,
                                onBlur: true,
                            },
                        }),
                    },
                }),
            );

            await flushPromises();
            expect(wrapper.find('[data-slot="form-closed-view"]').exists()).toBe(true);
            expect(wrapper.find('[data-slot="form-closed-view"]').attributes('data-status')).toBe(
                testCase.status,
            );
            expect(wrapper.find('[data-slot="form-closed-status-badge"]').text()).toBe(
                testCase.badge,
            );
            expect(wrapper.text()).toContain(testCase.title);
            expect(wrapper.find('form').exists()).toBe(false);
            expect(wrapper.find('button[type="submit"]').exists()).toBe(false);
            expect(wrapper.find('[data-slot="presence-banner"]').exists()).toBe(false);
            expect(wrapper.vm.runtime.availability?.value?.open).toBe(false);

            await wrapper.vm.submit();
            wrapper.unmount();
        }

        expect(harness.join).not.toHaveBeenCalled();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('renders FormComparisonView in FormRenderer and FormView when mode is comparison and suppresses telemetry/partial capture', async () => {
        const fetchMock = vi.fn<typeof fetch>();
        vi.stubGlobal('fetch', fetchMock);

        const schema = makeSchema('comparison', {
            originalValues: { email: 'old@example.com', notes: 'Same note' },
            proposedValues: { email: 'new@example.com', notes: 'Same note' },
            telemetry: { enabled: true, endpoint: '/_forms/telemetry' },
            partialCapture: {
                enabled: true,
                endpoint: '/_forms/partial',
                fields: ['email'],
                onStepChange: true,
                onBlur: true,
            },
        });

        const renderer = track(mount(FormRenderer, { props: { schema } }));
        await flushPromises();

        expect(renderer.find('[data-slot="form-comparison-view"]').exists()).toBe(true);
        expect(renderer.find('form').exists()).toBe(false);
        expect(renderer.find('button[type="submit"]').exists()).toBe(false);

        const emailRow = renderer.find('tr[data-comparison-row="email"]');
        expect(emailRow.attributes('data-status')).toBe('changed');
        expect(emailRow.find('th[scope="row"]').text()).toBe('Email address');
        expect(emailRow.find('[data-comparison-col="original"]').text()).toContain(
            'old@example.com',
        );
        expect(emailRow.find('[data-comparison-col="proposed"]').text()).toContain(
            'new@example.com',
        );

        const notesRow = renderer.find('tr[data-comparison-row="notes"]');
        expect(notesRow.attributes('data-status')).toBe('unchanged');
        expect(notesRow.find('th[scope="row"]').text()).toBe('Notes');

        // Standalone FormView also handles comparison mode
        const formView = track(mount(FormView, { props: { schema } }));
        await flushPromises();
        expect(formView.find('[data-mode="comparison"]').exists()).toBe(true);
        expect(formView.find('[data-slot="form-comparison-view"]').exists()).toBe(true);

        // Zero telemetry or partial capture requests in comparison/view modes
        expect(fetchMock).not.toHaveBeenCalled();

        const viewOnly = track(
            mount(FormRenderer, {
                props: {
                    schema: makeSchema('view', {
                        telemetry: { enabled: true, endpoint: '/_forms/telemetry' },
                        partialCapture: {
                            enabled: true,
                            endpoint: '/_forms/partial',
                            fields: ['email'],
                            onStepChange: true,
                            onBlur: true,
                        },
                    }),
                },
            }),
        );
        viewOnly.vm.runtime.handleFieldBlur('email');
        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('renders FormPresenceBanner with mocked window.Echo and silently no-ops when window.Echo is absent', async () => {
        // Silent no-op when window.Echo is absent
        deleteEcho();
        const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});
        const warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => {});

        const noEchoWrapper = track(
            mount(FormRenderer, {
                props: {
                    schema: makeSchema('single_page', {
                        presence: {
                            enabled: true,
                            channel: 'form-builder.presence.demo.1',
                            softLock: true,
                            currentUserId: 1,
                        },
                    }),
                },
            }),
        );

        expect(noEchoWrapper.find('[data-slot="presence-banner"]').exists()).toBe(false);
        expect(noEchoWrapper.vm.runtime.presence?.peers.value).toEqual([]);
        expect(errorSpy).not.toHaveBeenCalled();
        expect(warnSpy).not.toHaveBeenCalled();
        noEchoWrapper.unmount();

        // With mocked window.Echo
        const harness = createMockEcho();
        installEcho(harness.echo);

        const wrapper = track(
            mount(FormRenderer, {
                props: {
                    schema: makeSchema('single_page', {
                        presence: {
                            enabled: true,
                            channel: 'form-builder.presence.demo.42',
                            softLock: true,
                            currentUserId: 1,
                        },
                    }),
                },
            }),
        );

        expect(harness.join).toHaveBeenCalledWith('form-builder.presence.demo.42');
        expect(wrapper.findComponent(FormPresenceBanner).exists()).toBe(true);
        expect(wrapper.find('[data-slot="presence-banner"]').exists()).toBe(false);
        const presenceLiveRegion = wrapper
            .findComponent(FormPresenceBanner)
            .find('[role="status"][aria-live="polite"]');
        expect(presenceLiveRegion.exists()).toBe(true);
        expect(presenceLiveRegion.classes()).toContain('sr-only');
        expect(presenceLiveRegion.text()).toBe('');

        harness.emitHere([
            { id: 1, name: 'Current User' },
            { id: 2, name: 'Maya' },
        ]);
        harness.emitWhisper('editing', {
            userId: 2,
            userName: 'Maya',
            fieldPath: 'notes',
        });
        await nextTick();

        const banner = wrapper.find('[data-slot="presence-banner"]');
        expect(banner.exists()).toBe(true);
        expect(banner.attributes('role')).toBeUndefined();
        expect(banner.text()).toContain('Maya is also viewing this form');
        expect(banner.text()).toContain('Notes');
        expect(presenceLiveRegion.text()).toContain('Maya is also viewing this form');
        expect(presenceLiveRegion.text()).toContain('Notes');
        expect(wrapper.vm.runtime.softLockedFields?.value).toEqual(['notes']);

        harness.emitJoining({ id: 3, name: 'Leo' });
        await nextTick();
        expect(banner.text()).toContain('Maya and Leo are viewing this form');
        expect(presenceLiveRegion.text()).toContain('Maya and Leo are viewing this form');

        wrapper.unmount();
        expect(harness.leave).toHaveBeenCalledWith('form-builder.presence.demo.42');
    });

    it('renders FieldReviewBadge via FieldWrapper, locks approved fields read-only, and sends POST/PATCH with X-Form-Context-Token', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (rawUrl, init) => {
            const method = (init?.method ?? 'GET').toUpperCase();
            if (method === 'POST') {
                const payload = JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>;
                return new Response(
                    JSON.stringify({
                        comment: {
                            id: 'rev-new',
                            fieldPath: payload.fieldPath,
                            authorName: 'Reviewer',
                            status: payload.status ?? 'comment',
                            body: payload.body ?? '',
                            createdAt: '2026-12-21T10:00:00Z',
                            resolvedAt: null,
                        },
                    }),
                    { status: 201, headers: { 'content-type': 'application/json' } },
                );
            }
            if (method === 'PATCH') {
                const payload = JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>;
                return new Response(
                    JSON.stringify({
                        comment: {
                            id: String(rawUrl).split('/').pop(),
                            fieldPath: 'notes',
                            authorName: 'Jordan',
                            status: payload.status,
                            body: 'Please clarify this note.',
                            createdAt: '2026-12-20T12:00:00Z',
                            resolvedAt: '2026-12-21T11:00:00Z',
                        },
                        reviews: {
                            lockedFields: [],
                            flaggedFields: [],
                        },
                    }),
                    { status: 200, headers: { 'content-type': 'application/json' } },
                );
            }
            return new Response(null, { status: 404 });
        });
        vi.stubGlobal('fetch', fetchMock);

        const disabledWrapper = track(
            mount(FormRenderer, {
                props: { schema: makeSchema('single_page') },
            }),
        );
        expect(disabledWrapper.find('[data-slot="field-review-badge"]').exists()).toBe(false);
        disabledWrapper.unmount();

        const wrapper = track(
            mount(FormRenderer, {
                attachTo: document.body,
                props: {
                    schema: makeSchema('single_page', {
                        reviews: {
                            enabled: true,
                            canReview: true,
                            endpoint: '/_forms/reviews',
                            lockApprovedOnChangesRequested: true,
                            lockedFields: ['email'],
                            flaggedFields: ['notes'],
                            targetType: 'record',
                            targetId: 'rec-42',
                        },
                        reviewComments: {
                            email: [
                                makeComment({
                                    id: 'rev-approved',
                                    fieldPath: 'email',
                                    status: 'approved',
                                    body: 'Verified.',
                                }),
                            ],
                            notes: [makeComment()],
                        },
                    }),
                },
            }),
        );

        const emailWrapper = wrapper.find('[data-form-field="email"]');
        const emailInput = emailWrapper.find('input').element as HTMLInputElement;
        expect(emailWrapper.attributes('data-state')).toBe('readonly');
        expect(emailInput.readOnly).toBe(true);
        expect(wrapper.vm.runtime.isFieldLocked?.('email')).toBe(true);
        expect(wrapper.vm.runtime.isFieldFlagged?.('notes')).toBe(true);
        expect(wrapper.vm.runtime.lockedFields?.value).toEqual(['email']);
        expect(wrapper.vm.runtime.flaggedFields?.value).toEqual(['notes']);

        // User edit to locked approved field is blocked in UX while server stays authoritative
        wrapper.vm.runtime.setValue('email', 'tampered@example.com');
        expect(wrapper.vm.runtime.getValue('email')).toBe('alice@example.com');

        const emailBadge = emailWrapper.find('[data-slot="field-review-badge"]');
        expect(emailBadge.attributes('data-review-state')).toBe('locked');
        expect(emailBadge.attributes('data-locked')).toBe('true');

        // Open notes review popover, resolve the changes_requested comment (PATCH), then post a comment (POST)
        const notesWrapper = wrapper.find('[data-form-field="notes"]');
        const notesInput = notesWrapper.find('input').element as HTMLInputElement;
        expect(notesInput.readOnly).toBe(false);

        await notesWrapper.find('[data-slot="field-review-trigger"]').trigger('click');
        await flushPromises();
        const resolveBtn = document.body.querySelector<HTMLButtonElement>(
            '[data-review-action="resolve"]',
        );
        expect(resolveBtn).not.toBeNull();
        resolveBtn!.click();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const patchCall = parseFetchCall(fetchMock, 0);
        expect(patchCall.method).toBe('PATCH');
        expect(patchCall.url).toBe('/_forms/reviews/rev-1');
        expect(patchCall.headers.get('X-Form-Context-Token')).toBe('ctx-3c-token');
        expect(patchCall.body).toEqual({ status: 'resolved' });
        expect(wrapper.emitted('review-status')?.[0]?.[0]).toMatchObject({
            fieldPath: 'notes',
            commentId: 'rev-1',
            status: 'resolved',
        });
        // Server lock update in PATCH response unlocks previously locked field reactively
        expect(wrapper.vm.runtime.isFieldLocked?.('email')).toBe(false);
        await nextTick();
        expect(emailInput.readOnly).toBe(false);

        // Post a follow-up comment -> POST
        const composer = document.body.querySelector<HTMLTextAreaElement>(
            '[data-review-composer]',
        );
        expect(composer).not.toBeNull();
        composer!.value = 'Added full details';
        composer!.dispatchEvent(new Event('input', { bubbles: true }));
        await nextTick();
        const submitBtn = document.body.querySelector<HTMLButtonElement>('[data-review-submit]');
        expect(submitBtn).not.toBeNull();
        expect(submitBtn!.disabled).toBe(false);
        expect(submitBtn!.type).toBe('button');
        expect(
            document.body.querySelector('[data-slot="field-review-popover"] form'),
        ).toBeNull();
        submitBtn!.click();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        const postCall = parseFetchCall(fetchMock, 1);
        expect(postCall.method).toBe('POST');
        expect(postCall.url).toBe('/_forms/reviews');
        expect(postCall.headers.get('X-Form-Context-Token')).toBe('ctx-3c-token');
        expect(postCall.body).toEqual({
            targetType: 'record',
            targetId: 'rec-42',
            fieldPath: 'notes',
            body: 'Added full details',
            status: 'comment',
        });
        expect(wrapper.emitted('review-comment')?.[0]?.[0]).toMatchObject({
            fieldPath: 'notes',
            comment: { id: 'rev-new', body: 'Added full details' },
        });
        expect(wrapper.vm.runtime.getFieldReviews?.('notes')).toHaveLength(2);
        wrapper.unmount();
        document.body.innerHTML = '';

        // Cross-origin review endpoint rejected safely without calling fetch
        const crossOrigin = track(
            mount(FormRenderer, {
                props: {
                    schema: makeSchema('single_page', {
                        reviews: {
                            enabled: true,
                            canReview: true,
                            endpoint: 'https://evil.example/reviews',
                            lockApprovedOnChangesRequested: true,
                            lockedFields: [],
                            flaggedFields: [],
                        },
                    }),
                },
            }),
        );
        const result = await crossOrigin.vm.runtime.submitReviewComment?.('notes', 'Blocked');
        expect(result).toBeNull();
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('fires usePartialCapture on step change and blur strictly with allowlisted fields', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => {
            return new Response(null, { status: 204 });
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = track(
            mount(FormRenderer, {
                props: {
                    schema: makeMultiStepSchema({
                        partialCapture: {
                            enabled: true,
                            endpoint: '/_forms/partial',
                            fields: ['email', 'city'],
                            onStepChange: true,
                            onBlur: true,
                        },
                    }),
                },
            }),
        );

        // Blur on non-allowlisted field does not trigger capture
        wrapper.vm.runtime.handleFieldBlur('secret');
        vi.advanceTimersByTime(300);
        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();

        // Blur on allowlisted field triggers capture strictly with allowlisted keys
        wrapper.vm.runtime.setValue('email', 'lead@example.com');
        wrapper.vm.runtime.handleFieldBlur('email');
        vi.advanceTimersByTime(250);
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const blurCall = parseFetchCall(fetchMock, 0);
        expect(blurCall.method).toBe('POST');
        expect(blurCall.url).toBe('/_forms/partial');
        expect(blurCall.headers.get('X-Form-Context-Token')).toBe('ctx-3c-token');
        expect(blurCall.body).toEqual({
            values: { email: 'lead@example.com', city: 'Austin' },
            lastStep: 'contact',
        });
        expect(blurCall.body?.values).not.toHaveProperty('secret');

        // Step change triggers capture with updated lastStep and strictly allowlisted fields
        await wrapper.vm.runtime.nextStep();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        const stepCall = parseFetchCall(fetchMock, 1);
        expect(stepCall.body).toEqual({
            values: { email: 'lead@example.com', city: 'Austin' },
            lastStep: 'location',
        });
        expect(stepCall.body?.values).not.toHaveProperty('secret');

        // Moving back triggers capture with previous step name
        wrapper.vm.runtime.previousStep();
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(3);
        expect(parseFetchCall(fetchMock, 2).body).toEqual({
            values: { email: 'lead@example.com', city: 'Austin' },
            lastStep: 'contact',
        });
    });

    it('falls back to draft targetType/activeDraftId, guards null targetId, rejects >180 char paths, and recomputes locks when omitted', async () => {
        let postSeq = 0;
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (rawUrl, init) => {
            const method = (init?.method ?? 'GET').toUpperCase();
            if (method === 'POST') {
                postSeq += 1;
                const payload = JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>;
                return new Response(
                    JSON.stringify({
                        comment: {
                            id: `rev-post-${postSeq}`,
                            fieldPath: payload.fieldPath,
                            authorName: 'Reviewer',
                            status: payload.status ?? 'comment',
                            body: payload.body ?? '',
                            createdAt: '2026-12-21T12:00:00Z',
                            resolvedAt: null,
                        },
                    }),
                    { status: 201, headers: { 'content-type': 'application/json' } },
                );
            }
            if (method === 'PATCH') {
                const payload = JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>;
                return new Response(
                    JSON.stringify({
                        comment: {
                            id: String(rawUrl).split('/').pop(),
                            fieldPath: 'notes',
                            authorName: 'Reviewer',
                            status: payload.status,
                            body: 'Fix this',
                            createdAt: '2026-12-21T12:00:00Z',
                            resolvedAt: '2026-12-21T12:05:00Z',
                        },
                    }),
                    { status: 200, headers: { 'content-type': 'application/json' } },
                );
            }
            return new Response(null, { status: 404 });
        });
        vi.stubGlobal('fetch', fetchMock);

        // Missing targetId and activeDraftId returns null without calling fetch
        const noTarget = track(
            mount(FormRenderer, {
                props: {
                    schema: makeSchema('single_page', {
                        reviews: {
                            enabled: true,
                            canReview: true,
                            endpoint: '/_forms/reviews',
                            lockApprovedOnChangesRequested: true,
                            lockedFields: [],
                            flaggedFields: [],
                        },
                    }),
                },
            }),
        );
        expect(await noTarget.vm.runtime.submitReviewComment?.('notes', 'No target')).toBeNull();
        expect(fetchMock).not.toHaveBeenCalled();
        noTarget.unmount();

        // Fallback to targetType: 'draft' and drafts.activeDraftId + live lock recomputation
        const wrapper = track(
            mount(FormRenderer, {
                props: {
                    schema: makeSchema('single_page', {
                        drafts: {
                            enabled: true,
                            activeDraftId: 'draft-abc',
                            endpoint: '/_forms/drafts',
                            availableDrafts: [],
                        },
                        reviews: {
                            enabled: true,
                            canReview: true,
                            endpoint: '/_forms/reviews',
                            lockApprovedOnChangesRequested: true,
                            lockedFields: [],
                            flaggedFields: [],
                        },
                        reviewComments: {
                            email: [
                                makeComment({
                                    id: 'rev-email-ok',
                                    fieldPath: 'email',
                                    status: 'approved',
                                    body: 'Looks good',
                                    createdAt: '2026-12-21T09:00:00Z',
                                }),
                            ],
                        },
                    }),
                },
            }),
        );

        // Path length > 180 rejected; length 180 accepted
        const overLimitPath = 'a'.repeat(181);
        expect(await wrapper.vm.runtime.submitReviewComment?.(overLimitPath, 'Too long')).toBeNull();
        expect(fetchMock).not.toHaveBeenCalled();

        const exactLimitPath = 'a'.repeat(180);
        const exactResult = await wrapper.vm.runtime.submitReviewComment?.(
            exactLimitPath,
            'Exact limit',
            'comment',
        );
        expect(exactResult?.fieldPath).toBe(exactLimitPath);
        expect(parseFetchCall(fetchMock, 0).body).toMatchObject({
            targetType: 'draft',
            targetId: 'draft-abc',
            fieldPath: exactLimitPath,
        });

        // POST changes_requested with omitted lockedFields/flaggedFields locks approved email locally
        await wrapper.vm.runtime.submitReviewComment?.('notes', 'Fix this', 'changes_requested');
        expect(parseFetchCall(fetchMock, 1).body).toEqual({
            targetType: 'draft',
            targetId: 'draft-abc',
            fieldPath: 'notes',
            body: 'Fix this',
            status: 'changes_requested',
        });
        expect(wrapper.vm.runtime.flaggedFields?.value).toEqual(['notes']);
        expect(wrapper.vm.runtime.lockedFields?.value).toEqual(['email']);
        expect(wrapper.vm.runtime.isFieldLocked?.('email')).toBe(true);

        // PATCH resolved with omitted lockedFields/flaggedFields unlocks email locally
        await wrapper.vm.runtime.updateReviewStatus?.('rev-post-2', 'resolved');
        expect(wrapper.vm.runtime.flaggedFields?.value).toEqual([]);
        expect(wrapper.vm.runtime.lockedFields?.value).toEqual([]);
        expect(wrapper.vm.runtime.isFieldLocked?.('email')).toBe(false);
    });

    it('cancels pending partial capture on submit, stops on terminal submit success, and re-enables on schema swap', async () => {
        vi.useFakeTimers();
        let abortedCount = 0;
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (rawUrl, init) => {
            const url = String(rawUrl);
            if (url === '/_forms/partial') {
                return new Promise<Response>((resolve, reject) => {
                    init?.signal?.addEventListener('abort', () => {
                        abortedCount += 1;
                        reject(new DOMException('Aborted', 'AbortError'));
                    });
                    if (url === '/_forms/partial' && !init?.signal?.aborted) {
                        resolve(new Response(null, { status: 204 }));
                    }
                });
            }
            return new Response(
                JSON.stringify({ formId: 'form-3c-single_page', postSubmit: 'stay_and_rehydrate' }),
                { status: 200, headers: { 'content-type': 'application/json' } },
            );
        });
        vi.stubGlobal('fetch', fetchMock);

        const schemaRef = ref<FormSchema>(
            makeSchema('single_page', {
                partialCapture: {
                    enabled: true,
                    endpoint: '/_forms/partial',
                    fields: ['email'],
                    onStepChange: true,
                    onBlur: true,
                },
            }),
        );

        const Host = defineComponent({
            setup() {
                return () => h(FormProvider, { schema: schemaRef.value, submitMode: 'json' });
            },
        });
        const wrapper = track(mount(Host));
        const provider = wrapper.findComponent(FormProvider);
        const runtime = (provider.vm as { runtime: { handleFieldBlur: (p: string) => void; setValue: (p: string, v: unknown) => void; submit: () => Promise<void> } }).runtime;

        // Pending debounced blur is cancelled when submit() begins
        runtime.setValue('email', 'race@example.com');
        runtime.handleFieldBlur('email');
        await runtime.submit();
        vi.advanceTimersByTime(500);
        await flushPromises();

        const partialCallsBeforeSwap = fetchMock.mock.calls.filter(
            ([u]) => String(u) === '/_forms/partial',
        );
        expect(partialCallsBeforeSwap).toHaveLength(0);
        expect(abortedCount).toBe(0);

        // After terminal submit success, further blurs do NOT fire partial capture
        runtime.setValue('email', 'after-submit@example.com');
        runtime.handleFieldBlur('email');
        vi.advanceTimersByTime(500);
        await flushPromises();
        expect(
            fetchMock.mock.calls.filter(([u]) => String(u) === '/_forms/partial'),
        ).toHaveLength(0);

        // Swapping schema.id re-enables partial capture cleanly
        schemaRef.value = makeSchema('single_page', {
            id: 'form-3c-swapped',
            partialCapture: {
                enabled: true,
                endpoint: '/_forms/partial',
                fields: ['email'],
                onStepChange: true,
                onBlur: true,
            },
        });
        await nextTick();

        runtime.setValue('email', 'swapped@example.com');
        runtime.handleFieldBlur('email');
        vi.advanceTimersByTime(250);
        await flushPromises();
        expect(
            fetchMock.mock.calls.filter(([u]) => String(u) === '/_forms/partial'),
        ).toHaveLength(1);
    });

    it('wires FormField focus/blur to announceEditing when soft-lock presence is enabled', async () => {
        const harness = createMockEcho();
        installEcho(harness.echo);

        const presenceWrapper = track(
            mount(FormRenderer, {
                props: {
                    schema: makeSchema('single_page', {
                        presence: {
                            enabled: true,
                            channel: 'forms.presence.focus-test',
                            softLock: true,
                            currentUserId: 1,
                        },
                    }),
                },
            }),
        );

        const emailInput = presenceWrapper.find('[data-form-field="email"] input');
        await emailInput.trigger('focus');
        expect(harness.whisper).toHaveBeenCalledWith('editing', {
            userId: 1,
            userName: 'Someone',
            fieldPath: 'email',
        });

        await emailInput.trigger('blur');
        expect(harness.whisper).toHaveBeenCalledWith('editing', {
            userId: 1,
            userName: 'Someone',
            fieldPath: null,
        });
        presenceWrapper.unmount();

        // Non-presence forms do not whisper on focus/blur
        harness.whisper.mockClear();
        const plainWrapper = track(
            mount(FormRenderer, {
                props: { schema: makeSchema('single_page') },
            }),
        );
        const plainInput = plainWrapper.find('[data-form-field="email"] input');
        await plainInput.trigger('focus');
        await plainInput.trigger('blur');
        expect(harness.whisper).not.toHaveBeenCalled();
    });

    it('forwards review events and guards comparison/closed modes in FormProvider, FormModal, FormRenderer, and FormView', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (rawUrl, init) => {
            const method = (init?.method ?? 'GET').toUpperCase();
            return new Response(
                JSON.stringify({
                    comment: {
                        id: method === 'PATCH' ? String(rawUrl).split('/').pop() : 'rev-forwarded',
                        fieldPath: 'notes',
                        authorName: 'Reviewer',
                        status: method === 'PATCH' ? 'resolved' : 'comment',
                        body: 'Forwarded comment',
                        createdAt: '2026-12-21T12:00:00Z',
                        resolvedAt: method === 'PATCH' ? '2026-12-21T12:05:00Z' : null,
                    },
                }),
                { status: method === 'PATCH' ? 200 : 201, headers: { 'content-type': 'application/json' } },
            );
        });
        vi.stubGlobal('fetch', fetchMock);

        const reviewSchema = makeSchema('modal', {
            reviews: {
                enabled: true,
                canReview: true,
                endpoint: '/_forms/reviews',
                lockApprovedOnChangesRequested: true,
                lockedFields: [],
                flaggedFields: ['notes'],
                targetType: 'record',
                targetId: 'rec-99',
            },
            reviewComments: {
                notes: [makeComment({ id: 'rev-1', fieldPath: 'notes' })],
            },
        });

        // FormProvider forwards review-comment & review-status
        const providerWrapper = track(
            mount(FormProvider, { props: { schema: reviewSchema } }),
        );
        const providerRuntime = (providerWrapper.vm as {
            runtime: {
                submitReviewComment: (f: string, b: string, s?: 'comment') => Promise<unknown>;
                updateReviewStatus: (id: string, s: 'resolved') => Promise<unknown>;
            };
        }).runtime;
        await providerRuntime.submitReviewComment('notes', 'Forwarded comment', 'comment');
        await providerRuntime.updateReviewStatus('rev-1', 'resolved');
        expect(providerWrapper.emitted('review-comment')).toHaveLength(1);
        expect(providerWrapper.emitted('review-status')).toHaveLength(1);
        providerWrapper.unmount();

        // FormProvider unifies read-only/closed guard for comparison & closed availability
        for (const guardedSchema of [
            makeSchema('comparison', {
                spam: {
                    drivers: ['honeypot'],
                    honeypot: { fieldName: '_hp', tokenField: '_hp_token', token: 'tok' },
                },
            }),
            makeSchema('single_page', {
                availability: {
                    open: false,
                    status: 'closed',
                    opensAt: null,
                    closesAt: null,
                    remaining: 0,
                    closedView: null,
                },
                spam: {
                    drivers: ['honeypot'],
                    honeypot: { fieldName: '_hp', tokenField: '_hp_token', token: 'tok' },
                },
            }),
        ]) {
            let injectedViewMode: ComputedRef<boolean> | undefined;
            const Consumer = defineComponent({
                setup() {
                    injectedViewMode = inject(FORM_VIEW_MODE_KEY);
                    return () => h('div', 'slot');
                },
            });
            const guardedWrapper = track(
                mount(FormProvider, {
                    props: { schema: guardedSchema },
                    slots: { default: () => h(Consumer) },
                }),
            );
            expect(injectedViewMode?.value).toBe(true);
            expect(guardedWrapper.find('input[name="_hp"]').exists()).toBe(false);
            expect(guardedWrapper.find('[data-slot="confirm-modal"]').exists()).toBe(false);
            await guardedWrapper.find('form').trigger('submit');
            await flushPromises();
            expect(guardedWrapper.emitted('submit-success')).toBeUndefined();
            guardedWrapper.unmount();
        }

        // FormModal forwards review events
        const modalWrapper = track(
            mount(FormModal, {
                attachTo: document.body,
                props: { open: true, schema: reviewSchema },
            }),
        );
        await flushPromises();
        const innerProvider = modalWrapper.findComponent(FormProvider);
        const modalRuntime = (innerProvider.vm as {
            runtime: {
                submitReviewComment: (f: string, b: string, s?: 'comment') => Promise<unknown>;
                updateReviewStatus: (id: string, s: 'resolved') => Promise<unknown>;
            };
        }).runtime;
        await modalRuntime.submitReviewComment('notes', 'Modal comment', 'comment');
        await modalRuntime.updateReviewStatus('rev-1', 'resolved');
        expect(modalWrapper.emitted('review-comment')).toHaveLength(1);
        expect(modalWrapper.emitted('review-status')).toHaveLength(1);
        modalWrapper.unmount();
        document.body.innerHTML = '';

        // FormModal renders FormClosedView & suppresses ActionArea
        const closedModal = track(
            mount(FormModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    schema: makeSchema('modal', {
                        availability: {
                            open: false,
                            status: 'closed',
                            opensAt: null,
                            closesAt: null,
                            remaining: 0,
                            closedView: { title: 'Closed modal', message: 'No longer accepting.' },
                        },
                    }),
                },
            }),
        );
        await flushPromises();
        expect(document.body.querySelector('[data-slot="form-closed-view"]')).not.toBeNull();
        expect(document.body.querySelector('form')).toBeNull();
        expect(document.body.querySelector('button[type="submit"]')).toBeNull();
        closedModal.unmount();
        document.body.innerHTML = '';

        // FormModal renders FormComparisonView & suppresses ActionArea
        const comparisonModal = track(
            mount(FormModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    schema: makeSchema('comparison', {
                        originalValues: { email: 'old@example.com' },
                        proposedValues: { email: 'new@example.com' },
                    }),
                },
            }),
        );
        await flushPromises();
        expect(document.body.querySelector('[data-slot="form-comparison-view"]')).not.toBeNull();
        expect(document.body.querySelector('form')).toBeNull();
        expect(document.body.querySelector('button[type="submit"]')).toBeNull();
        comparisonModal.unmount();
        document.body.innerHTML = '';

        // Standalone FormView renders FormComparisonView and FormClosedView outside <form>
        const comparisonView = track(
            mount(FormView, {
                props: {
                    schema: makeSchema('comparison', {
                        originalValues: { email: 'a@example.com' },
                        proposedValues: { email: 'b@example.com' },
                    }),
                },
            }),
        );
        expect(comparisonView.find('[data-slot="form-comparison-view"]').exists()).toBe(true);
        expect(comparisonView.find('form').exists()).toBe(false);

        const closedView = track(
            mount(FormView, {
                props: {
                    schema: makeSchema('view', {
                        availability: {
                            open: false,
                            status: 'closed',
                            opensAt: null,
                            closesAt: null,
                            remaining: 0,
                            closedView: null,
                        },
                    }),
                },
            }),
        );
        expect(closedView.find('[data-slot="form-closed-view"]').exists()).toBe(true);
        expect(closedView.find('form').exists()).toBe(false);

        // FormRenderer forwards baseHeadingLevel to FormComparisonView
        const compRenderer = track(
            mount(FormRenderer, {
                props: {
                    baseHeadingLevel: 3,
                    schema: makeSchema('comparison', {
                        originalValues: { email: 'a@example.com' },
                        proposedValues: { email: 'b@example.com' },
                    }),
                },
            }),
        );
        const compCmp = compRenderer.findComponent(FormComparisonView);
        expect(compCmp.exists()).toBe(true);
        expect(
            compCmp.vm.$attrs['base-heading-level'] ??
                (compCmp.props() as unknown as Record<string, unknown>).baseHeadingLevel,
        ).toBe(3);
    });

    it('suppresses FormDebugInspector in comparison mode even when dev.inspectorEnabled is true', async () => {
        const dev = {
            inspectorEnabled: true,
            redactedPaths: [],
            fakeDataEndpoint: null,
        };

        const comparisonRenderer = track(
            mount(FormRenderer, {
                props: {
                    schema: makeSchema('comparison', {
                        originalValues: { email: 'old@example.com' },
                        proposedValues: { email: 'new@example.com' },
                        dev,
                    }),
                },
            }),
        );
        await vi.dynamicImportSettled();
        await flushPromises();

        expect(comparisonRenderer.find('[data-slot="form-comparison-view"]').exists()).toBe(true);
        expect(comparisonRenderer.find('[data-slot="debug-inspector-toggle"]').exists()).toBe(false);

        const standardRenderer = track(
            mount(FormRenderer, {
                props: {
                    schema: makeSchema('single_page', { dev }),
                },
            }),
        );
        await vi.dynamicImportSettled();
        await flushPromises();

        expect(standardRenderer.find('[data-slot="debug-inspector-toggle"]').exists()).toBe(true);
    });
});
