<script setup lang="ts">
import { computed } from 'vue';
import type { PresenceEditor, PresencePeer } from '../../composables/useFormPresence';

const {
    peers,
    softLockedFields = [],
    activeEditorsByField = undefined,
    fieldLabels = undefined,
} = defineProps<{
    peers: readonly PresencePeer[];
    softLockedFields?: readonly string[];
    activeEditorsByField?: Readonly<Record<string, PresenceEditor>>;
    fieldLabels?: Readonly<Record<string, string>>;
}>();

function resolvePeerName(peer: PresencePeer | undefined): string {
    const trimmed = peer?.name.trim();
    return trimmed && trimmed.length > 0 ? trimmed : 'Someone';
}

function resolveFieldLabel(path: string): string {
    if (fieldLabels && Object.prototype.hasOwnProperty.call(fieldLabels, path)) {
        const mapped = fieldLabels[path]?.trim();
        if (mapped && mapped.length > 0) {
            return mapped;
        }
    }
    return path;
}

const presenceText = computed<string>(() => {
    const count = peers.length;
    if (count === 0) {
        return '';
    }
    const first = resolvePeerName(peers[0]);
    if (count === 1) {
        return `${first} is also viewing this form`;
    }
    if (count === 2) {
        const second = resolvePeerName(peers[1]);
        return `${first} and ${second} are viewing this form`;
    }
    const othersCount = count - 1;
    return `${first} and ${othersCount} others are viewing this form`;
});

const lockedFieldList = computed<readonly string[]>(() => {
    if (softLockedFields.length > 0) {
        return softLockedFields;
    }
    return activeEditorsByField ? Object.keys(activeEditorsByField) : [];
});

const softLockNotice = computed<string>(() => {
    if (lockedFieldList.value.length === 0) {
        return '';
    }
    return `Currently being edited: ${lockedFieldList.value.map(resolveFieldLabel).join(', ')}`;
});

const liveAnnouncement = computed<string>(() => {
    if (!presenceText.value) {
        return '';
    }
    return softLockNotice.value
        ? `${presenceText.value}. ${softLockNotice.value}`
        : presenceText.value;
});
</script>

<template>
    <span role="status" aria-live="polite" aria-atomic="true" class="sr-only">
        {{ liveAnnouncement }}
    </span>
    <div
        v-if="peers.length > 0"
        data-slot="presence-banner"
        class="flex items-start gap-2.5 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface-muted px-4 py-2.5 text-start text-sm text-fb-foreground print:hidden"
    >
        <svg
            class="mt-0.5 size-4 shrink-0 text-fb-primary"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
            stroke-linejoin="round"
            aria-hidden="true"
        >
            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
            <circle cx="9" cy="7" r="4" />
            <path d="M22 21v-2a4 4 0 0 0-3-3.87" />
            <path d="M16 3.13a4 4 0 0 1 0 7.75" />
        </svg>
        <div class="min-w-0 flex-1 space-y-0.5">
            <p class="font-medium">{{ presenceText }}</p>
            <p v-if="softLockNotice" class="text-xs text-fb-warning">
                {{ softLockNotice }}
            </p>
        </div>
    </div>
</template>
