<script setup lang="ts">
import {
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuPortal,
    DropdownMenuRoot,
    DropdownMenuTrigger,
    SelectContent,
    SelectGroup,
    SelectIcon,
    SelectItem,
    SelectItemIndicator,
    SelectItemText,
    SelectLabel,
    SelectPortal,
    SelectRoot,
    SelectTrigger,
    SelectValue,
    SelectViewport,
} from 'reka-ui';
import { computed, nextTick, shallowRef, useId, useTemplateRef } from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type { FilterPresetSummary, FilterPresetVisibility } from '../../types/ux';

const {
    systemPresets,
    ownPresets,
    sharedPresets,
    activeRef = null,
    defaultRef = null,
    isModified = false,
    allowShared = false,
    saving = false,
    staleWarning = null,
    announcement = '',
    teleportTo = undefined,
} = defineProps<{
    systemPresets: readonly FilterPresetSummary[];
    ownPresets: readonly FilterPresetSummary[];
    sharedPresets: readonly FilterPresetSummary[];
    activeRef?: string | null;
    defaultRef?: string | null;
    isModified?: boolean;
    allowShared?: boolean;
    saving?: boolean;
    staleWarning?: string | null;
    announcement?: string;
    teleportTo?: string | HTMLElement;
}>();

const emit = defineEmits<{
    apply: [presetRef: string];
    save: [name: string, visibility: FilterPresetVisibility];
    rename: [presetRef: string, name: string];
    duplicate: [presetRef: string, name: string];
    remove: [presetRef: string];
    'set-default': [presetRef: string | null];
    'toggle-visibility': [presetRef: string, visibility: FilterPresetVisibility];
}>();

const labelId = useId();
const valueId = useId();
const triggerId = useId();
const saveNameId = useId();
const saveErrorId = useId();
const saveVisId = useId();
const renameNameId = useId();
const renameErrorId = useId();
const saveNameInputRef = useTemplateRef<HTMLInputElement>('saveNameInputEl');
const renameNameInputRef = useTemplateRef<HTMLInputElement>('renameNameInputEl');

const saveDialogOpen = shallowRef<boolean>(false);
const saveName = shallowRef<string>('');
const saveVisibility = shallowRef<FilterPresetVisibility>('private');
const saveError = shallowRef<string>('');

const renameDialogOpen = shallowRef<boolean>(false);
const renameTarget = shallowRef<FilterPresetSummary | null>(null);
const renameMode = shallowRef<'rename' | 'duplicate'>('rename');
const renameName = shallowRef<string>('');
const renameError = shallowRef<string>('');

const deleteDialogOpen = shallowRef<boolean>(false);
const deleteTarget = shallowRef<FilterPresetSummary | null>(null);

const allPresets = computed<FilterPresetSummary[]>(() => [
    ...systemPresets,
    ...ownPresets,
    ...sharedPresets,
]);

const activePreset = computed<FilterPresetSummary | null>(
    () => (activeRef ? (allPresets.value.find((item) => item.ref === activeRef) ?? null) : null),
);

function handleSelect(raw: unknown): void {
    if (typeof raw === 'string' && raw.length > 0) {
        emit('apply', raw);
    }
}

function openSaveDialog(): void {
    saveName.value = '';
    saveVisibility.value = 'private';
    saveError.value = '';
    saveDialogOpen.value = true;
}

async function submitSave(): Promise<void> {
    const trimmed = saveName.value.trim();
    if (!trimmed) {
        saveError.value = 'Enter a name for this filter preset.';
        await nextTick();
        saveNameInputRef.value?.focus();
        return;
    }
    saveDialogOpen.value = false;
    emit('save', trimmed, allowShared ? saveVisibility.value : 'private');
}

function openRenameDialog(preset: FilterPresetSummary, mode: 'rename' | 'duplicate'): void {
    renameTarget.value = preset;
    renameMode.value = mode;
    renameName.value = mode === 'duplicate' ? `${preset.name} (copy)` : preset.name;
    renameError.value = '';
    renameDialogOpen.value = true;
}

async function submitRename(): Promise<void> {
    const target = renameTarget.value;
    const trimmed = renameName.value.trim();
    if (!target || !trimmed) {
        renameError.value = 'Enter a preset name.';
        await nextTick();
        renameNameInputRef.value?.focus();
        return;
    }
    renameDialogOpen.value = false;
    if (renameMode.value === 'duplicate') {
        emit('duplicate', target.ref, trimmed);
    } else {
        emit('rename', target.ref, trimmed);
    }
}

function openDeleteDialog(preset: FilterPresetSummary): void {
    deleteTarget.value = preset;
    deleteDialogOpen.value = true;
}

function confirmDelete(): void {
    const target = deleteTarget.value;
    deleteDialogOpen.value = false;
    deleteTarget.value = null;
    if (target) {
        emit('remove', target.ref);
    }
}
</script>

<template>
    <div data-slot="filter-presets" class="flex flex-wrap items-center gap-2 text-start">
        <label :id="labelId" :for="triggerId" class="sr-only">
            Saved filters
        </label>

        <SelectRoot
            :model-value="activeRef ?? undefined"
            @update:model-value="handleSelect"
        >
            <SelectTrigger
                :id="triggerId"
                :aria-labelledby="`${labelId} ${valueId}`"
                class="fb-touch-target inline-flex min-w-44 items-center justify-between gap-2 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm text-fb-foreground hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            >
                <SelectValue :id="valueId" placeholder="Saved filters">
                    <span v-if="activePreset" class="inline-flex items-center gap-1.5">
                        <span>{{ activePreset.name }}</span>
                        <span v-if="isModified" class="text-xs text-fb-muted">(modified)</span>
                        <span
                            v-if="activePreset.stale"
                            class="rounded border border-fb-warning/60 bg-fb-warning/10 px-1 text-[10px] font-medium text-fb-foreground"
                        >
                            Stale
                        </span>
                    </span>
                </SelectValue>
                <SelectIcon aria-hidden="true">
                    <svg
                        class="size-4 text-fb-muted"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="m6 9 6 6 6-6" />
                    </svg>
                </SelectIcon>
            </SelectTrigger>

            <SelectPortal :to="teleportTo">
                <SelectContent
                    position="popper"
                    :side-offset="4"
                    class="z-50 max-h-72 min-w-[var(--reka-select-trigger-width)] overflow-y-auto rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface p-1 text-fb-foreground shadow-lg"
                >
                    <SelectViewport class="space-y-1">
                        <SelectGroup v-if="systemPresets.length > 0">
                            <SelectLabel class="px-2 py-1 text-xs font-semibold text-fb-muted">
                                Suggested
                            </SelectLabel>
                            <SelectItem
                                v-for="preset in systemPresets"
                                :key="preset.ref"
                                :value="preset.ref"
                                class="flex cursor-pointer items-center justify-between gap-2 rounded-[var(--radius-fb-input)] px-3 py-1.5 text-sm outline-none data-[highlighted]:bg-fb-surface-muted"
                            >
                                <SelectItemText>{{ preset.name }}</SelectItemText>
                                <SelectItemIndicator class="text-xs font-medium text-fb-primary">
                                    Active
                                </SelectItemIndicator>
                            </SelectItem>
                        </SelectGroup>

                        <SelectGroup v-if="ownPresets.length > 0">
                            <SelectLabel class="px-2 py-1 text-xs font-semibold text-fb-muted">
                                My filters
                            </SelectLabel>
                            <SelectItem
                                v-for="preset in ownPresets"
                                :key="preset.ref"
                                :value="preset.ref"
                                class="flex cursor-pointer items-center justify-between gap-2 rounded-[var(--radius-fb-input)] px-3 py-1.5 text-sm outline-none data-[highlighted]:bg-fb-surface-muted"
                            >
                                <SelectItemText>
                                    {{ preset.name }}
                                    <span v-if="preset.stale" class="ms-1 text-xs text-fb-muted">(stale)</span>
                                </SelectItemText>
                                <SelectItemIndicator class="text-xs font-medium text-fb-primary">
                                    Active
                                </SelectItemIndicator>
                            </SelectItem>
                        </SelectGroup>

                        <SelectGroup v-if="sharedPresets.length > 0">
                            <SelectLabel class="px-2 py-1 text-xs font-semibold text-fb-muted">
                                Shared
                            </SelectLabel>
                            <SelectItem
                                v-for="preset in sharedPresets"
                                :key="preset.ref"
                                :value="preset.ref"
                                class="flex cursor-pointer items-center justify-between gap-2 rounded-[var(--radius-fb-input)] px-3 py-1.5 text-sm outline-none data-[highlighted]:bg-fb-surface-muted"
                            >
                                <SelectItemText>
                                    {{ preset.name }}
                                    <span v-if="preset.owner" class="ms-1 text-xs text-fb-muted">
                                        ({{ preset.owner.name }})
                                    </span>
                                </SelectItemText>
                                <SelectItemIndicator class="text-xs font-medium text-fb-primary">
                                    Active
                                </SelectItemIndicator>
                            </SelectItem>
                        </SelectGroup>

                        <p
                            v-if="allPresets.length === 0"
                            class="px-3 py-2 text-xs text-fb-muted"
                        >
                            No saved filters yet.
                        </p>
                    </SelectViewport>
                </SelectContent>
            </SelectPortal>
        </SelectRoot>

        <DropdownMenuRoot v-if="activePreset">
            <DropdownMenuTrigger
                class="fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1.5 text-xs font-medium text-fb-foreground hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                aria-label="Manage active filter preset"
            >
                Options
            </DropdownMenuTrigger>
            <DropdownMenuPortal :to="teleportTo">
                <DropdownMenuContent
                    :side-offset="4"
                    class="z-50 min-w-44 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface p-1 text-sm text-fb-foreground shadow-lg"
                >
                    <DropdownMenuItem
                        class="cursor-pointer rounded-[var(--radius-fb-input)] px-3 py-1.5 outline-none data-[highlighted]:bg-fb-surface-muted"
                        @select="emit('set-default', defaultRef === activePreset.ref ? null : activePreset.ref)"
                    >
                        {{ defaultRef === activePreset.ref ? 'Clear default' : 'Set as default' }}
                    </DropdownMenuItem>

                    <DropdownMenuItem
                        v-if="activePreset.source === 'system'"
                        class="cursor-pointer rounded-[var(--radius-fb-input)] px-3 py-1.5 outline-none data-[highlighted]:bg-fb-surface-muted"
                        @select="openRenameDialog(activePreset, 'duplicate')"
                    >
                        Duplicate as my filter
                    </DropdownMenuItem>

                    <template v-if="activePreset.editable">
                        <DropdownMenuItem
                            class="cursor-pointer rounded-[var(--radius-fb-input)] px-3 py-1.5 outline-none data-[highlighted]:bg-fb-surface-muted"
                            @select="openRenameDialog(activePreset, 'rename')"
                        >
                            Rename
                        </DropdownMenuItem>

                        <DropdownMenuItem
                            v-if="allowShared"
                            class="cursor-pointer rounded-[var(--radius-fb-input)] px-3 py-1.5 outline-none data-[highlighted]:bg-fb-surface-muted"
                            @select="
                                emit(
                                    'toggle-visibility',
                                    activePreset.ref,
                                    activePreset.visibility === 'shared' ? 'private' : 'shared',
                                )
                            "
                        >
                            {{ activePreset.visibility === 'shared' ? 'Make private' : 'Share' }}
                        </DropdownMenuItem>

                        <DropdownMenuItem
                            class="cursor-pointer rounded-[var(--radius-fb-input)] px-3 py-1.5 text-fb-danger outline-none data-[highlighted]:bg-fb-danger/10"
                            @select="openDeleteDialog(activePreset)"
                        >
                            Delete
                        </DropdownMenuItem>
                    </template>
                </DropdownMenuContent>
            </DropdownMenuPortal>
        </DropdownMenuRoot>

        <button
            type="button"
            :disabled="saving"
            :class="
                cn(
                    'fb-touch-target inline-flex items-center rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium focus-visible:outline-none focus-visible:ring-2',
                    ACTION_VARIANT_CLASSES.outline,
                )
            "
            @click="openSaveDialog"
        >
            Save current filters…
        </button>

        <p v-if="staleWarning" role="status" class="w-full text-xs text-fb-warning">
            {{ staleWarning }}
        </p>

        <span role="status" aria-live="polite" aria-atomic="true" class="sr-only">
            {{ announcement }}
        </span>

        <DialogRoot :open="saveDialogOpen" @update:open="saveDialogOpen = $event">
            <DialogPortal :to="teleportTo">
                <DialogOverlay class="fixed inset-0 z-50 bg-black/50" />
                <DialogContent class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-sm -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2">
                    <DialogTitle class="text-base font-semibold">Save current filters</DialogTitle>
                    <DialogDescription class="mt-1 text-sm text-fb-muted">
                        Give these filter settings a name to reuse them later.
                    </DialogDescription>

                    <form class="mt-4 space-y-3" @submit.prevent="submitSave">
                        <div class="space-y-1">
                            <label :for="saveNameId" class="block text-xs font-medium">
                                Preset name
                            </label>
                            <input
                                :id="saveNameId"
                                ref="saveNameInputEl"
                                v-model="saveName"
                                type="text"
                                maxlength="120"
                                :aria-invalid="saveError ? 'true' : undefined"
                                :aria-describedby="saveError ? saveErrorId : undefined"
                                class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            />
                            <p v-if="saveError" :id="saveErrorId" role="alert" class="text-xs text-fb-danger">
                                {{ saveError }}
                            </p>
                        </div>

                        <div v-if="allowShared" class="space-y-1">
                            <label :for="saveVisId" class="block text-xs font-medium">
                                Visibility
                            </label>
                            <select
                                :id="saveVisId"
                                v-model="saveVisibility"
                                class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-fb-ring"
                            >
                                <option value="private">Private</option>
                                <option value="shared">Shared with team</option>
                            </select>
                        </div>

                        <div class="flex justify-end gap-2 pt-2">
                            <button
                                type="button"
                                :class="cn('rounded-[var(--radius-fb-input)] px-3 py-1.5 text-sm font-medium', ACTION_VARIANT_CLASSES.outline)"
                                @click="saveDialogOpen = false"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                :class="cn('rounded-[var(--radius-fb-input)] px-3 py-1.5 text-sm font-medium', ACTION_VARIANT_CLASSES.primary)"
                            >
                                Save
                            </button>
                        </div>
                    </form>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>

        <DialogRoot :open="renameDialogOpen" @update:open="renameDialogOpen = $event">
            <DialogPortal :to="teleportTo">
                <DialogOverlay class="fixed inset-0 z-50 bg-black/50" />
                <DialogContent class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-sm -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2">
                    <DialogTitle class="text-base font-semibold">
                        {{ renameMode === 'duplicate' ? 'Duplicate preset' : 'Rename preset' }}
                    </DialogTitle>
                    <DialogDescription class="mt-1 text-sm text-fb-muted">
                        Choose a name for this filter preset.
                    </DialogDescription>

                    <form class="mt-4 space-y-3" @submit.prevent="submitRename">
                        <div class="space-y-1">
                            <label :for="renameNameId" class="block text-xs font-medium">
                                Preset name
                            </label>
                            <input
                                :id="renameNameId"
                                ref="renameNameInputEl"
                                v-model="renameName"
                                type="text"
                                maxlength="120"
                                :aria-invalid="renameError ? 'true' : undefined"
                                :aria-describedby="renameError ? renameErrorId : undefined"
                                class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            />
                            <p v-if="renameError" :id="renameErrorId" role="alert" class="text-xs text-fb-danger">
                                {{ renameError }}
                            </p>
                        </div>

                        <div class="flex justify-end gap-2 pt-2">
                            <button
                                type="button"
                                :class="cn('rounded-[var(--radius-fb-input)] px-3 py-1.5 text-sm font-medium', ACTION_VARIANT_CLASSES.outline)"
                                @click="renameDialogOpen = false"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                :class="cn('rounded-[var(--radius-fb-input)] px-3 py-1.5 text-sm font-medium', ACTION_VARIANT_CLASSES.primary)"
                            >
                                {{ renameMode === 'duplicate' ? 'Duplicate' : 'Rename' }}
                            </button>
                        </div>
                    </form>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>

        <DialogRoot :open="deleteDialogOpen" @update:open="deleteDialogOpen = $event">
            <DialogPortal :to="teleportTo">
                <DialogOverlay class="fixed inset-0 z-50 bg-black/50" />
                <DialogContent class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-sm -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2">
                    <DialogTitle class="text-base font-semibold">
                        Delete filter preset?
                    </DialogTitle>
                    <DialogDescription class="mt-1 text-sm text-fb-muted">
                        This will permanently delete "{{ deleteTarget?.name }}".
                    </DialogDescription>
                    <div class="mt-4 flex justify-end gap-2">
                        <button
                            type="button"
                            :class="cn('fb-touch-target rounded-[var(--radius-fb-input)] px-3 py-1.5 text-sm font-medium', ACTION_VARIANT_CLASSES.outline)"
                            @click="deleteDialogOpen = false"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] bg-fb-danger px-3 py-1.5 text-sm font-medium text-fb-danger-foreground hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-danger"
                            @click="confirmDelete"
                        >
                            Delete
                        </button>
                    </div>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>
    </div>
</template>
