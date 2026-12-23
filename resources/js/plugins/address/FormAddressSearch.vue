<script lang="ts">
import type { FieldComponentProps } from '../../types/schema';

export interface AddressSearchComponentProps extends FieldComponentProps<string | null> {
    fetchImpl?: typeof fetch;
    getBotClearance?: () => Promise<string | null | undefined>;
}
</script>

<script setup lang="ts">
import {
    ComboboxAnchor,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxInput,
    ComboboxItem,
    ComboboxPortal,
    ComboboxRoot,
    ComboboxViewport,
} from 'reka-ui';
import { computed, inject, nextTick, shallowRef, type InjectionKey } from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { buildFieldId } from '../../engine/id';
import type {
    AddressRetrieveResponse,
    AddressSearchConfig,
    AddressSuggestion,
} from '../../types/fields-additional';
import type { FieldSchema } from '../../types/schema';
import { useAddressLookup } from './useAddressLookup';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const props = defineProps<AddressSearchComponentProps>();

const emit = defineEmits<{
    'update:modelValue': [value: string | null];
    'manual-entry': [];
    retrieved: [response: AddressRetrieveResponse, appliedPaths: string[]];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);

function readAddressConfig(field: FieldSchema): AddressSearchConfig {
    const raw =
        (field.props.address as Partial<AddressSearchConfig> | undefined) ??
        (field as FieldSchema & { address?: Partial<AddressSearchConfig> }).address;
    const rawMaps =
        raw?.mapsTo ??
        ((raw as { targets?: Record<string, string> } | undefined)?.targets) ??
        {};
    const biasPath =
        raw?.countryFrom ??
        ((raw as { biasCountryPath?: string | null } | undefined)?.biasCountryPath) ??
        null;
    return {
        provider: typeof raw?.provider === 'string' ? raw.provider : 'null',
        suggestEndpoint: typeof raw?.suggestEndpoint === 'string' ? raw.suggestEndpoint : '',
        retrieveEndpoint: typeof raw?.retrieveEndpoint === 'string' ? raw.retrieveEndpoint : '',
        countries: Array.isArray(raw?.countries) ? raw.countries : [],
        countryFrom: typeof biasPath === 'string' ? biasPath : null,
        types: Array.isArray(raw?.types) ? raw.types : ['address'],
        mapsTo: rawMaps,
        overwriteDirty: raw?.overwriteDirty === true,
        manualEntryLabel:
            typeof raw?.manualEntryLabel === 'string' && raw.manualEntryLabel.trim().length > 0
                ? raw.manualEntryLabel
                : 'Enter address manually',
        minChars: typeof raw?.minChars === 'number' && raw.minChars >= 1 ? raw.minChars : 3,
        debounceMs: typeof raw?.debounceMs === 'number' && raw.debounceMs >= 0 ? raw.debounceMs : 250,
    };
}

const config = computed<AddressSearchConfig>(() => readAddressConfig(props.field));
const isControlDisabled = computed(() => props.disabled || props.readonly);
const open = shallowRef(false);

function focusTargetPath(targetPath: string): boolean {
    if (typeof document === 'undefined' || !targetPath) {
        return false;
    }
    const formId = runtime?.schema.value.id ?? 'form';
    const candidateById = document.getElementById(buildFieldId(formId, targetPath));
    if (candidateById instanceof HTMLElement) {
        candidateById.focus();
        return true;
    }
    const escapedName = targetPath.replace(/"/g, '\\"');
    const byName = document.querySelector<HTMLElement>(`[name="${escapedName}"]`);
    if (byName) {
        byName.focus();
        return true;
    }
    return false;
}

function focusAfterRetrieve(appliedPaths: string[]): void {
    const mapsTo = config.value.mapsTo;
    const line2Path = mapsTo.line_2;
    const orderedPaths = Object.values(mapsTo);

    if (runtime) {
        for (const path of orderedPaths) {
            const val = runtime.getValue(path);
            const isEmpty = val === null || val === undefined || String(val).trim() === '';
            if (isEmpty && focusTargetPath(path)) {
                return;
            }
        }
    }
    if (line2Path && focusTargetPath(line2Path)) {
        return;
    }
    const fallback = appliedPaths[0];
    if (fallback) {
        focusTargetPath(fallback);
    }
}

const lookup = useAddressLookup({
    fieldPath: props.field.path,
    suggestEndpoint: () => config.value.suggestEndpoint,
    retrieveEndpoint: () => config.value.retrieveEndpoint,
    biasCountryPath: () => config.value.countryFrom,
    mapsTo: () => config.value.mapsTo,
    overwriteDirty: () => config.value.overwriteDirty,
    minChars: () => config.value.minChars,
    debounceMs: () => config.value.debounceMs,
    getBotClearance: props.getBotClearance,
    fetchImpl: props.fetchImpl,
    onRetrieved: (response, appliedPaths) => {
        open.value = false;
        emit('update:modelValue', null);
        emit('retrieved', response, appliedPaths);
        void nextTick(() => focusAfterRetrieve(appliedPaths));
    },
});

const queryProxy = computed<string>({
    get: () => lookup.query.value,
    set: (val: string) => {
        lookup.setQuery(val);
        if (val.trim().length >= (config.value.minChars ?? 3)) {
            open.value = true;
        }
    },
});

function handleSuggestionSelect(suggestion: AddressSuggestion): void {
    if (isControlDisabled.value) {
        return;
    }
    if (suggestion.type === 'container') {
        open.value = true;
        void lookup.expand(suggestion.id);
        return;
    }
    void lookup.select(suggestion.id);
}

function handleModelSelect(rawId: unknown): void {
    if (typeof rawId !== 'string' || rawId.length === 0) {
        return;
    }
    const match = lookup.suggestions.value.find((item) => item.id === rawId);
    if (!match) {
        return;
    }
    handleSuggestionSelect(match);
}

function handleInputFocus(event: FocusEvent): void {
    lookup.onFocus();
    if (lookup.suggestions.value.length > 0) {
        open.value = true;
    }
    emit('focus', event);
}

function handleInputBlur(event: FocusEvent): void {
    lookup.onBlurWithoutSelect();
    emit('blur', event);
}

function handleManualEntry(): void {
    open.value = false;
    lookup.cancel();
    emit('manual-entry');
    const firstPath = config.value.mapsTo.line_1 ?? Object.values(config.value.mapsTo)[0];
    if (firstPath) {
        if (!focusTargetPath(firstPath) && runtime?.requestRevealPath) {
            runtime.requestRevealPath(firstPath);
        }
    }
}

const keptDirtyNote = computed<string | null>(() => {
    const kept = lookup.keptDirtyFields.value;
    if (kept.length === 0) {
        return null;
    }
    return `Kept your edited ${kept.join(', ')}.`;
});
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading || lookup.loading.value"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <div class="w-full space-y-2" data-slot="address-search">
                <ComboboxRoot
                    v-model:open="open"
                    :ignore-filter="true"
                    :disabled="isControlDisabled"
                    :reset-search-term-on-blur="false"
                    @update:model-value="handleModelSelect"
                >
                    <ComboboxAnchor class="relative flex w-full items-center">
                        <ComboboxInput
                            :id="id"
                            v-model="queryProxy"
                            type="text"
                            role="combobox"
                            autocomplete="off"
                            :placeholder="field.placeholder ?? 'Start typing an address…'"
                            :disabled="isControlDisabled"
                            :aria-describedby="describedBy"
                            :aria-invalid="invalid"
                            :aria-required="ariaRequired"
                            data-slot="field-input"
                            :class="cn(inputClasses, 'pe-9')"
                            @focus="handleInputFocus"
                            @blur="handleInputBlur"
                        />
                        <span
                            v-if="lookup.loading.value"
                            aria-hidden="true"
                            class="text-fb-muted pointer-events-none absolute end-2.5 inline-flex items-center"
                        >
                            <svg class="size-4 motion-safe:animate-spin" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                            </svg>
                        </span>
                    </ComboboxAnchor>

                    <ComboboxPortal>
                        <ComboboxContent
                            position="popper"
                            :side-offset="4"
                            class="border-fb-border bg-fb-surface text-fb-foreground max-h-72 w-[var(--reka-combobox-trigger-width)] min-w-56 overflow-hidden rounded-[var(--radius-fb-card)] border shadow-md"
                            :style="{ zIndex: 48 + Math.max(0, modalDepth - 1) * 10 }"
                        >
                            <ComboboxViewport class="max-h-72 overflow-y-auto p-1">
                                <ComboboxEmpty
                                    v-if="!lookup.loading.value && lookup.suggestions.value.length === 0"
                                    class="text-fb-muted px-3 py-2 text-center text-xs"
                                >
                                    No addresses found.
                                </ComboboxEmpty>

                                <ComboboxItem
                                    v-for="item in lookup.suggestions.value"
                                    :key="item.id"
                                    :value="item.id"
                                    :text-value="item.label"
                                    data-slot="address-suggestion"
                                    :data-type="item.type"
                                    class="fb-touch-target data-[highlighted]:bg-fb-surface-muted flex cursor-pointer items-center justify-between gap-2 rounded-[var(--radius-fb-input)] px-2.5 py-2 text-sm outline-none select-none"
                                    @select.prevent="handleSuggestionSelect(item)"
                                >
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate font-medium">{{ item.label }}</p>
                                        <p v-if="item.description" class="text-fb-muted truncate text-xs">
                                            {{ item.description }}
                                        </p>
                                    </div>
                                    <span
                                        v-if="item.type === 'container'"
                                        class="text-fb-muted shrink-0 text-sm"
                                    >
                                        <span aria-hidden="true">›</span>
                                        <span class="sr-only"> (more addresses)</span>
                                    </span>
                                </ComboboxItem>
                            </ComboboxViewport>
                        </ComboboxContent>
                    </ComboboxPortal>
                </ComboboxRoot>

                <p
                    v-if="lookup.error.value"
                    role="alert"
                    data-slot="address-error"
                    class="text-fb-danger text-xs"
                >
                    {{ lookup.error.value }}
                </p>

                <p
                    v-if="keptDirtyNote"
                    data-state="info"
                    data-slot="address-kept-dirty"
                    class="text-fb-muted text-xs"
                >
                    {{ keptDirtyNote }}
                </p>

                <div>
                    <button
                        type="button"
                        data-slot="address-manual-entry"
                        class="fb-touch-target text-fb-primary hover:underline focus-visible:ring-fb-ring inline-flex items-center rounded text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                        @click="handleManualEntry"
                    >
                        {{ config.manualEntryLabel }}
                    </button>
                </div>

                <span
                    class="sr-only"
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                    data-slot="address-announcement"
                >
                    {{ lookup.announcement.value }}
                </span>
            </div>
        </template>
    </FieldWrapper>
</template>
