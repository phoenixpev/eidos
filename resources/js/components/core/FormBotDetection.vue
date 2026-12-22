<script setup lang="ts">
import {
    Comment,
    Text,
    computed,
    nextTick,
    shallowRef,
    useSlots,
    useTemplateRef,
    watch,
    type ComponentPublicInstance,
    type VNode,
} from 'vue';
import { useHeadingLevel } from '../../composables/context';
import {
    DEFAULT_RECAPTCHA_DISCLOSURE,
    type BotDetectorDescriptor,
    type BotDisclosure,
    type BotDisclosureLink,
    type UseBotDetection,
} from '../../composables/useBotDetection';
import { cn } from '../../engine/cn';

const props = defineProps<{
    bot: UseBotDetection;
}>();

const slots = useSlots();
const headingLevel = useHeadingLevel();
const challengeHeadingTag = computed<string>(() => `h${headingLevel.value}`);
const rootElRef = useTemplateRef<HTMLDivElement>('rootEl');
const challengeHeadingRef = useTemplateRef<HTMLElement>('challengeHeading');
const consentFeedback = shallowRef<string | null>(null);
const consentAnnouncement = shallowRef('');
let previousChallengeFocusEl: HTMLElement | null = null;
const widgetRefCallbacks = new Map<
    string,
    (el: Element | ComponentPublicInstance | null) => void
>();

interface DisclosureSegmentText {
    kind: 'text';
    value: string;
    key: string;
}

interface DisclosureSegmentLink {
    kind: 'link';
    label: string;
    url: string;
    key: string;
}

type DisclosureSegment = DisclosureSegmentText | DisclosureSegmentLink;

function readStringProp(target: object, key: string): string {
    const value: unknown = Reflect.get(target, key);
    return typeof value === 'string' ? value : '';
}

function isSafeHttpsUrl(raw: string): boolean {
    try {
        const parsed = new URL(raw);
        return parsed.protocol === 'https:' && parsed.hostname.length > 0;
    } catch {
        return false;
    }
}

function isHiddenRecaptchaDescriptor(descriptor: BotDetectorDescriptor): boolean {
    if (descriptor.driver !== 'recaptcha') {
        return false;
    }
    const render: unknown = Reflect.get(descriptor, 'render');
    return typeof render === 'object' && render !== null && Reflect.get(render, 'badge') === 'hidden';
}

function isInlineBadgeDescriptor(descriptor: BotDetectorDescriptor): boolean {
    if (descriptor.driver !== 'recaptcha') {
        return false;
    }
    const render: unknown = Reflect.get(descriptor, 'render');
    return typeof render === 'object' && render !== null && Reflect.get(render, 'badge') === 'inline';
}

function hasVisibleSlotNodes(nodes: VNode[]): boolean {
    return nodes.some((node) => {
        if (node.type === Comment) {
            return false;
        }
        if (node.type === Text) {
            return typeof node.children === 'string' && node.children.trim().length > 0;
        }
        return true;
    });
}

function buildDisclosureSegments(disclosure: BotDisclosure): DisclosureSegment[] {
    const safeLinks: BotDisclosureLink[] = disclosure.links.filter(
        (link) => link.label.trim().length > 0 && isSafeHttpsUrl(link.url),
    );
    const segments: DisclosureSegment[] = [];
    let remaining = disclosure.text;
    let index = 0;

    const unmatchedLinks: BotDisclosureLink[] = [];
    for (const link of safeLinks) {
        const foundAt = remaining.indexOf(link.label);
        if (foundAt === -1) {
            unmatchedLinks.push(link);
            continue;
        }
        if (foundAt > 0) {
            segments.push({
                kind: 'text',
                value: remaining.slice(0, foundAt),
                key: `t-${index}`,
            });
            index += 1;
        }
        segments.push({
            kind: 'link',
            label: link.label,
            url: link.url,
            key: `l-${index}`,
        });
        index += 1;
        remaining = remaining.slice(foundAt + link.label.length);
    }

    if (remaining.length > 0) {
        segments.push({
            kind: 'text',
            value: remaining,
            key: `t-${index}`,
        });
        index += 1;
    }

    for (const link of unmatchedLinks) {
        segments.push({
            kind: 'text',
            value: ' ',
            key: `ts-${index}`,
        });
        index += 1;
        segments.push({
            kind: 'link',
            label: link.label,
            url: link.url,
            key: `lu-${index}`,
        });
        index += 1;
    }

    return segments;
}

const honeypotDescriptors = computed(() =>
    props.bot.detectors.value
        .filter((d) => d.driver === 'honeypot')
        .map((d) => ({
            name: d.name,
            fieldName: readStringProp(d, 'fieldName') || 'website',
        })),
);

const remoteDescriptors = computed(() =>
    props.bot.detectors.value
        .filter((d) => d.driver !== 'honeypot' && d.driver !== 'null' && d.driver !== 'fake')
        .map((d) => ({
            name: d.name,
            driver: d.driver,
            inlineBadge: isInlineBadgeDescriptor(d),
        })),
);

const hasHiddenBadge = computed<boolean>(() =>
    props.bot.detectors.value.some(isHiddenRecaptchaDescriptor),
);

const effectiveDisclosure = computed<BotDisclosure | null>(() => {
    if (props.bot.disclosure.value) {
        return props.bot.disclosure.value;
    }
    if (hasHiddenBadge.value) {
        return DEFAULT_RECAPTCHA_DISCLOSURE;
    }
    return null;
});

const disclosureSegments = computed<DisclosureSegment[]>(() =>
    effectiveDisclosure.value ? buildDisclosureSegments(effectiveDisclosure.value) : [],
);

const hasCustomNonEmptyDisclosureSlot = computed<boolean>(() => {
    const disclosureSlot = slots['bot-disclosure'];
    if (!disclosureSlot) {
        return false;
    }
    const rendered = disclosureSlot({ disclosure: effectiveDisclosure.value });
    if (hasVisibleSlotNodes(rendered)) {
        return true;
    }
    if (hasHiddenBadge.value) {
        console.error(
            '[@eidos/laravel-forms] recaptcha_branding_missing: Custom #bot-disclosure slot is empty while reCAPTCHA badge is hidden. Rendering mandatory default disclosure.',
        );
    }
    return false;
});

const challengeHeadingId = computed<string>(() => `fb-${props.bot.formId.value}-bot-challenge-heading`);
const challengeHintId = computed<string>(() => `fb-${props.bot.formId.value}-bot-challenge-hint`);
const stepUpName = computed<string>(() => props.bot.stepUpDescriptor.value?.name ?? '');
const stepUpContainerId = computed<string>(() => {
    const name = stepUpName.value || 'step-up';
    return `fb-${props.bot.formId.value}-bot-${name}`;
});

const consentPromptText = computed<string>(() => {
    const provider = props.bot.consent.value?.provider ?? 'our security provider';
    return `Verification by ${provider} is required to submit this form.`;
});

const effectiveLiveAnnouncement = computed<string>(
    () => consentAnnouncement.value || props.bot.liveAnnouncement.value,
);

function findFallbackFormFocusTarget(): HTMLElement | null {
    const form = rootElRef.value?.closest('form');
    if (!form) {
        return null;
    }
    const submitBtn = form.querySelector<HTMLElement>('button[type="submit"]:not([disabled])');
    if (submitBtn) {
        return submitBtn;
    }
    const focusables = form.querySelectorAll<HTMLElement>(
        'input:not([disabled]):not([tabindex="-1"]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), a[href]',
    );
    for (const candidate of focusables) {
        if (!candidate.closest('[data-slot="bot-honeypot"]')) {
            return candidate;
        }
    }
    return form instanceof HTMLElement ? form : null;
}

function getWidgetRef(
    name: string,
): (el: Element | ComponentPublicInstance | null) => void {
    const existing = widgetRefCallbacks.get(name);
    if (existing) {
        return existing;
    }
    const cb = (el: Element | ComponentPublicInstance | null): void => {
        if (el instanceof HTMLElement) {
            void props.bot.mountWidget(name, el);
        } else if (el === null) {
            void props.bot.mountWidget(name, null);
        }
    };
    widgetRefCallbacks.set(name, cb);
    return cb;
}

function handleHoneypotInput(name: string, event: Event): void {
    const target = event.target;
    if (target instanceof HTMLInputElement) {
        props.bot.setHoneypotValue(name, target.value);
    }
}

async function handleGrantConsent(): Promise<void> {
    const granted = await props.bot.grantConsent();
    if (granted) {
        consentFeedback.value = null;
        consentAnnouncement.value =
            'Verification enabled. You can continue completing this form.';
        await nextTick();
        findFallbackFormFocusTarget()?.focus();
        return;
    }
    consentFeedback.value =
        'Unable to update consent preferences. Please allow verification in your privacy settings or contact us another way.';
    consentAnnouncement.value = consentFeedback.value;
}

watch(
    () => props.bot.liveAnnouncement.value,
    (next) => {
        if (next) {
            consentAnnouncement.value = '';
        }
    },
);

watch(
    () => props.bot.challengeRequired.value,
    async (required, wasRequired) => {
        if (required) {
            const active = typeof document !== 'undefined' ? document.activeElement : null;
            previousChallengeFocusEl =
                active instanceof HTMLElement &&
                active !== document.body &&
                active !== document.documentElement &&
                !active.hasAttribute('disabled')
                    ? active
                    : null;
            await nextTick();
            challengeHeadingRef.value?.focus();
            return;
        }
        if (wasRequired) {
            const target =
                previousChallengeFocusEl && previousChallengeFocusEl.isConnected
                    ? previousChallengeFocusEl
                    : findFallbackFormFocusTarget();
            previousChallengeFocusEl = null;
            if (props.bot.stepUpDescriptor.value?.autoResubmit === false) {
                await nextTick();
                target?.focus();
            }
        }
    },
);
</script>

<template>
    <div
        v-if="props.bot.enabled.value"
        ref="rootEl"
        data-slot="bot-detection"
        :data-state="props.bot.status.value"
        :class="cn('space-y-3', hasHiddenBadge && 'fb-bot-hide-badge')"
    >
        <slot
            name="bot-detection"
            :status="props.bot.status.value"
            :challenge-required="props.bot.challengeRequired.value"
            :consent-required="props.bot.consentRequired.value"
            :disclosure="effectiveDisclosure"
            :error="props.bot.error.value"
            :error-message="props.bot.errorMessage.value"
            :grant-consent="handleGrantConsent"
        >
            <span
                role="status"
                aria-live="polite"
                aria-atomic="true"
                data-slot="bot-status"
                class="sr-only"
            >
                {{ effectiveLiveAnnouncement }}
            </span>

            <div
                v-for="hp in honeypotDescriptors"
                :key="hp.name"
                aria-hidden="true"
                data-slot="bot-honeypot"
                class="fb-bot-honeypot"
            >
                <label :for="`fb-${props.bot.formId.value}-hp-${hp.name}`">
                    Leave this field empty
                </label>
                <input
                    :id="`fb-${props.bot.formId.value}-hp-${hp.name}`"
                    type="text"
                    :name="hp.fieldName"
                    :value="props.bot.honeypotValues.value[hp.name] ?? ''"
                    autocomplete="off"
                    tabindex="-1"
                    data-1p-ignore
                    data-lpignore="true"
                    data-bwignore="true"
                    data-form-type="other"
                    aria-hidden="true"
                    @input="handleHoneypotInput(hp.name, $event)"
                />
            </div>

            <div
                v-if="props.bot.consentRequired.value"
                data-slot="bot-consent"
                data-state="consent-required"
                role="region"
                aria-label="Bot protection consent"
                class="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface-muted p-3 text-start text-sm text-fb-foreground"
            >
                <slot
                    name="bot-consent"
                    :consent="props.bot.consent.value"
                    :grant-consent="handleGrantConsent"
                >
                    <p class="min-w-0 flex-1 text-fb-foreground">
                        {{ consentPromptText }}
                    </p>
                    <button
                        type="button"
                        class="inline-flex shrink-0 items-center justify-center rounded-[var(--radius-fb-input)] bg-fb-primary px-3 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target motion-safe:transition-colors hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2"
                        @click="handleGrantConsent"
                    >
                        Allow and continue
                    </button>
                    <p
                        v-if="consentFeedback"
                        data-slot="bot-consent-feedback"
                        class="w-full text-xs text-fb-danger"
                    >
                        {{ consentFeedback }}
                    </p>
                </slot>
            </div>

            <div
                v-for="detector in remoteDescriptors"
                :key="detector.name"
                :id="`fb-${props.bot.formId.value}-bot-${detector.name}`"
                :ref="getWidgetRef(detector.name)"
                :data-slot="detector.inlineBadge ? 'bot-badge' : 'bot-widget'"
                :data-form-bot="detector.name"
            />

            <div
                v-if="props.bot.challengeRequired.value && props.bot.stepUpDescriptor.value"
                role="group"
                :aria-labelledby="challengeHeadingId"
                :aria-describedby="challengeHintId"
                data-slot="bot-challenge"
                class="space-y-2 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface-muted p-4 text-start motion-safe:transition-opacity motion-safe:duration-150"
            >
                <slot
                    name="bot-challenge"
                    :step-up="props.bot.stepUpDescriptor.value"
                    :heading-id="challengeHeadingId"
                    :hint-id="challengeHintId"
                >
                    <component
                        :is="challengeHeadingTag"
                        :id="challengeHeadingId"
                        ref="challengeHeading"
                        tabindex="-1"
                        class="text-sm font-semibold text-fb-foreground focus:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    >
                        Please confirm you're human
                    </component>
                    <p :id="challengeHintId" class="text-sm text-fb-muted">
                        Complete the verification below to continue.
                    </p>
                    <div
                        :id="stepUpContainerId"
                        :ref="getWidgetRef(stepUpName)"
                        data-slot="bot-widget"
                        :data-form-bot="stepUpName"
                        class="min-w-0 overflow-x-auto"
                    />
                </slot>
            </div>

            <div
                v-if="props.bot.error.value && props.bot.errorMessage.value"
                role="alert"
                data-slot="bot-error"
                class="flex items-start gap-2 rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-start text-sm text-fb-danger"
            >
                <svg
                    class="mt-0.5 size-4 shrink-0"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    aria-hidden="true"
                >
                    <circle cx="12" cy="12" r="9" />
                    <path d="M12 8v4m0 4h.01" stroke-linecap="round" />
                </svg>
                <p class="min-w-0 flex-1">{{ props.bot.errorMessage.value }}</p>
            </div>

            <p
                v-if="effectiveDisclosure"
                data-slot="bot-disclosure"
                class="text-start text-sm text-fb-muted"
            >
                <slot v-if="hasCustomNonEmptyDisclosureSlot" name="bot-disclosure" :disclosure="effectiveDisclosure" />
                <template v-else>
                    <template v-for="segment in disclosureSegments" :key="segment.key">
                        <a
                            v-if="segment.kind === 'link'"
                            :href="segment.url"
                            rel="noopener"
                            class="underline underline-offset-2 hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        >
                            {{ segment.label }}
                        </a>
                        <template v-else>{{ segment.value }}</template>
                    </template>
                </template>
            </p>
        </slot>
    </div>
</template>

<style scoped>
.fb-bot-honeypot {
    position: absolute;
    inset-inline-start: -10000px;
    inline-size: 1px;
    block-size: 1px;
    overflow: hidden;
}

.fb-bot-hide-badge :deep(.grecaptcha-badge) {
    visibility: hidden;
}
</style>
