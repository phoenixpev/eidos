<script setup lang="ts">
import { nextTick, onBeforeUnmount, shallowRef, watch } from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';

const props = withDefaults(
    defineProps<{
        reference: string;
        label?: string;
        copyAriaLabel?: string;
        copiedText?: string;
        resetDelayMs?: number;
    }>(),
    {
        label: 'Reference',
        copyAriaLabel: 'Copy reference',
        copiedText: 'Copied',
        resetDelayMs: 2500,
    },
);

const emit = defineEmits<{
    copied: [reference: string];
    copyError: [error: unknown];
}>();

const copied = shallowRef(false);
const announcement = shallowRef('');
let resetTimer: ReturnType<typeof setTimeout> | null = null;
let unmounted = false;

function clearResetTimer(): void {
    if (resetTimer !== null) {
        clearTimeout(resetTimer);
        resetTimer = null;
    }
}

async function setAnnouncement(message: string, expectedValue: string): Promise<void> {
    if (announcement.value !== '') {
        announcement.value = '';
        await nextTick();
        if (unmounted || expectedValue !== props.reference) {
            return;
        }
    }
    announcement.value = message;
}

function scheduleReset(): void {
    clearResetTimer();
    const delay = Number.isFinite(props.resetDelayMs) && props.resetDelayMs > 0
        ? props.resetDelayMs
        : 2500;
    resetTimer = setTimeout(() => {
        resetTimer = null;
        copied.value = false;
        announcement.value = '';
    }, delay);
}

function legacyCopyFallback(text: string): boolean {
    if (typeof document === 'undefined' || !document.body) {
        return false;
    }
    const previousFocus =
        document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.setAttribute('aria-hidden', 'true');
    textarea.tabIndex = -1;
    textarea.style.position = 'fixed';
    textarea.style.top = '-9999px';
    textarea.style.left = '-9999px';
    textarea.style.opacity = '0';

    try {
        document.body.appendChild(textarea);
        textarea.select();
        textarea.setSelectionRange(0, text.length);
        return typeof document.execCommand === 'function' && document.execCommand('copy');
    } catch {
        return false;
    } finally {
        if (textarea.parentNode) {
            textarea.parentNode.removeChild(textarea);
        }
        if (previousFocus && previousFocus.isConnected) {
            previousFocus.focus();
        }
    }
}

async function copyText(text: string): Promise<boolean> {
    if (
        typeof navigator !== 'undefined' &&
        navigator.clipboard &&
        typeof navigator.clipboard.writeText === 'function'
    ) {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch {
            return legacyCopyFallback(text);
        }
    }
    return legacyCopyFallback(text);
}

async function handleCopy(): Promise<void> {
    const value = props.reference;
    if (!value) {
        return;
    }
    try {
        const succeeded = await copyText(value);
        if (unmounted || value !== props.reference) {
            return;
        }
        if (succeeded) {
            copied.value = true;
            await setAnnouncement(props.copiedText, value);
            if (unmounted || value !== props.reference) {
                return;
            }
            emit('copied', value);
            scheduleReset();
        } else {
            copied.value = false;
            await setAnnouncement('Could not copy reference', value);
            if (unmounted || value !== props.reference) {
                return;
            }
            emit('copyError', new Error('Clipboard copy is not available.'));
            scheduleReset();
        }
    } catch (error) {
        if (unmounted || value !== props.reference) {
            return;
        }
        copied.value = false;
        await setAnnouncement('Could not copy reference', value);
        if (unmounted || value !== props.reference) {
            return;
        }
        emit('copyError', error);
        scheduleReset();
    }
}

watch(
    () => props.reference,
    () => {
        clearResetTimer();
        copied.value = false;
        announcement.value = '';
    },
);

onBeforeUnmount(() => {
    unmounted = true;
    clearResetTimer();
});
</script>

<template>
    <div data-slot="reference-display" class="space-y-0.5">
        <span v-if="props.label" class="block text-xs font-medium text-fb-foreground">
            {{ props.label }}
        </span>
        <div class="inline-flex flex-wrap items-center gap-2">
            <code
                data-slot="reference-value"
                class="select-all font-mono text-sm font-semibold text-fb-foreground tabular-nums"
            >
                {{ props.reference }}
            </code>
            <button
                type="button"
                data-slot="reference-copy-button"
                :aria-label="props.copyAriaLabel"
                :class="
                    cn(
                        'inline-flex items-center justify-center gap-1 rounded-[var(--radius-fb-input)] px-2 py-1 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 print:hidden',
                        ACTION_VARIANT_CLASSES.outline,
                    )
                "
                @click="handleCopy"
            >
                <svg
                    v-if="copied"
                    class="size-3.5 text-fb-success"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    aria-hidden="true"
                >
                    <path d="M20 6 9 17l-5-5" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
                <svg
                    v-else
                    class="size-3.5"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    aria-hidden="true"
                >
                    <rect x="9" y="9" width="13" height="13" rx="2" />
                    <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" />
                </svg>
                <span v-if="copied" aria-hidden="true" class="text-fb-success">
                    {{ props.copiedText }}
                </span>
            </button>
            <span
                role="status"
                aria-live="polite"
                aria-atomic="true"
                data-slot="reference-copy-status"
                class="sr-only"
            >
                {{ announcement }}
            </span>
        </div>
    </div>
</template>
