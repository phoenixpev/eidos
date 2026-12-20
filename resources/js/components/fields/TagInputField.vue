<script setup lang="ts">
import {
    TagsInputClear,
    TagsInputInput,
    TagsInputItem,
    TagsInputItemDelete,
    TagsInputItemText,
    TagsInputRoot,
} from 'reka-ui';
import { computed, shallowRef, watch } from 'vue';
import { useOptionalFormRuntime, useRepeaterRow } from '../../composables/context';
import { useRemoteOptions } from '../../composables/useRemoteOptions';
import { cn } from '../../engine/cn';
import type { FieldComponentProps, OptionItem } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';
import OptionTemplateRenderer from './shared/OptionTemplateRenderer.vue';
import RemoteOptionsFooter from './shared/RemoteOptionsFooter.vue';

type TagValue = Array<string | number>;

const props = defineProps<FieldComponentProps<TagValue | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: TagValue];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();

const inputText = shallowRef('');
const showSuggestions = shallowRef(false);

const isRemote = computed(() => props.field.remote !== null);
const optionTemplate = computed(() => props.field.remote?.optionTemplate ?? 'simple');
const hasStaticOptions = computed(() => !isRemote.value && props.field.options.length > 0);
const hasSuggestions = computed(() => isRemote.value || hasStaticOptions.value);

const maxTags = computed<number>(() => {
    const raw = props.field.props.maxTags ?? props.field.props.max;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? raw : 0;
});

const delimiter = computed<string>(() => {
    const raw = props.field.props.delimiter;
    return typeof raw === 'string' && raw.length > 0 ? raw : ',';
});

const allowDuplicates = computed(() => props.field.props.allowDuplicates === true);
const addOnBlur = computed(() => props.field.props.addOnBlur !== false);
const addOnPaste = computed(() => props.field.props.addOnPaste !== false);

const effectiveFieldState = computed(() =>
    runtime ? runtime.getFieldState(props.field, rowScope.value) : null,
);

const tags = computed<string[]>(() =>
    Array.isArray(props.modelValue) ? props.modelValue.map((v) => String(v)) : [],
);

const remote = useRemoteOptions({
    path: () => props.field.path,
    remote: () => props.field.remote,
    contextToken: () => runtime?.contextToken.value ?? '',
    state: () => runtime?.values ?? {},
    rowScope: () => rowScope.value,
    visible: () => effectiveFieldState.value?.visible ?? true,
    fetchAllowed: () => effectiveFieldState.value?.fetchAllowed ?? true,
    currentValue: () => props.modelValue ?? [],
    onClearValue: () => {
        emit('update:modelValue', []);
    },
    onLoaded: (payload) => {
        runtime?.emitEvent('remote-loaded', payload);
    },
});

const allKnownOptions = computed<OptionItem[]>(() =>
    isRemote.value
        ? remote.optionsWithPinned.value
        : (effectiveFieldState.value?.options ?? props.field.options),
);

const labelMap = computed(() => {
    const map = new Map<string, string>();
    for (const opt of allKnownOptions.value) {
        map.set(String(opt.value), opt.label);
    }
    for (const opt of remote.selectedOptions.value) {
        map.set(String(opt.value), opt.label);
    }
    return map;
});

const filteredSuggestions = computed<OptionItem[]>(() => {
    if (!hasSuggestions.value) {
        return [];
    }
    const existing = new Set(tags.value);
    const list = allKnownOptions.value.filter(
        (opt) => allowDuplicates.value || !existing.has(String(opt.value)),
    );
    if (isRemote.value) {
        return list;
    }
    const term = inputText.value.trim().toLowerCase();
    if (!term) {
        return list;
    }
    return list.filter(
        (opt) =>
            opt.label.toLowerCase().includes(term) ||
            String(opt.value).toLowerCase().includes(term),
    );
});

const isControlDisabled = computed(
    () => props.disabled || props.readonly || remote.isWaiting.value,
);

const effectivePlaceholder = computed(() => {
    if (remote.isWaiting.value) {
        return remote.waitingPlaceholder.value ?? 'Select a parent option first';
    }
    return props.field.placeholder ?? 'Add tag...';
});

function tagLabel(tag: string): string {
    return labelMap.value.get(tag) ?? tag;
}

function handleTagsUpdate(raw: unknown): void {
    if (!Array.isArray(raw)) {
        emit('update:modelValue', []);
        return;
    }
    const next = raw
        .map((item) => (typeof item === 'string' || typeof item === 'number' ? String(item).trim() : ''))
        .filter((item) => item.length > 0);
    emit('update:modelValue', next);
    if (isRemote.value) {
        remote.syncSelectedFromValues(next);
    }
}

function selectSuggestion(opt: OptionItem): void {
    if (isControlDisabled.value || opt.disabled) {
        return;
    }
    if (maxTags.value > 0 && tags.value.length >= maxTags.value) {
        return;
    }
    const valStr = String(opt.value);
    if (!allowDuplicates.value && tags.value.includes(valStr)) {
        return;
    }
    const next = [...tags.value, valStr];
    emit('update:modelValue', next);
    if (isRemote.value) {
        const pinned = [...remote.selectedOptions.value, opt];
        remote.pinSelected(pinned);
    }
    inputText.value = '';
}

function handleInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    inputText.value = target.value;
    showSuggestions.value = true;
    if (isRemote.value) {
        remote.setSearch(target.value);
    }
}

function handleFocus(event: FocusEvent): void {
    showSuggestions.value = true;
    if (isRemote.value && !remote.isWaiting.value && !remote.hasLoaded.value) {
        void remote.fetchOptions({ targetPage: 1 });
    }
    emit('focus', event);
}

function handleBlur(event: FocusEvent): void {
    const related = event.relatedTarget as Node | null;
    const container = (event.currentTarget as HTMLElement | null)?.closest('[data-tag-container]');
    if (!related || !container || !container.contains(related)) {
        showSuggestions.value = false;
    }
    emit('blur', event);
}

watch(
    () => props.modelValue,
    (next) => {
        if (isRemote.value) {
            remote.syncSelectedFromValues(next);
        }
    },
);

watch(
    () => tags.value.length,
    (nextLen, prevLen) => {
        if (nextLen > prevLen) {
            inputText.value = '';
        }
    },
);
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :disabled="isControlDisabled"
        :readonly="readonly"
        :required="required"
        :loading="loading || remote.loading.value"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <div data-tag-container class="relative space-y-1.5">
                <TagsInputRoot
                    :model-value="tags"
                    :disabled="isControlDisabled"
                    :required="required"
                    :max="maxTags"
                    :delimiter="delimiter"
                    :duplicate="allowDuplicates"
                    :add-on-blur="addOnBlur"
                    :add-on-paste="addOnPaste"
                    :name="field.path"
                    :class="
                        cn(
                            inputClasses,
                            'flex min-h-10 flex-wrap items-center gap-1.5 py-1.5',
                            'focus-within:ring-2 focus-within:ring-fb-ring',
                        )
                    "
                    @update:model-value="handleTagsUpdate"
                >
                    <TagsInputItem
                        v-for="tag in tags"
                        :key="tag"
                        :value="tag"
                        class="border-fb-border bg-fb-surface-muted text-fb-foreground inline-flex max-w-full items-center gap-1 rounded-[var(--radius-fb-input)] border ps-2 pe-1 py-0.5 text-xs font-medium"
                    >
                        <TagsInputItemText class="truncate">
                            {{ tagLabel(tag) }}
                        </TagsInputItemText>
                        <TagsInputItemDelete
                            v-if="!isControlDisabled"
                            :aria-label="`Remove ${tagLabel(tag)}`"
                            class="text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex size-4 shrink-0 items-center justify-center rounded-sm focus-visible:outline-none focus-visible:ring-2"
                        >
                            <svg
                                aria-hidden="true"
                                class="size-3"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M18 6 6 18" />
                                <path d="m6 6 12 12" />
                            </svg>
                        </TagsInputItemDelete>
                    </TagsInputItem>

                    <TagsInputInput
                        :id="id"
                        :value="inputText"
                        :placeholder="effectivePlaceholder"
                        :disabled="isControlDisabled"
                        :aria-describedby="describedBy"
                        :aria-invalid="invalid"
                        :aria-required="ariaRequired"
                        data-slot="field-input"
                        class="placeholder:text-fb-muted/80 min-w-24 flex-1 bg-transparent text-sm outline-none"
                        @input="handleInput"
                        @focus="handleFocus"
                        @blur="handleBlur"
                    />

                    <TagsInputClear
                        v-if="!isControlDisabled && tags.length > 0"
                        type="button"
                        aria-label="Clear all tags"
                        class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring ms-auto inline-flex items-center justify-center rounded-sm px-1 text-xs focus-visible:outline-none focus-visible:ring-2"
                    >
                        Clear
                    </TagsInputClear>
                </TagsInputRoot>

                <div
                    v-if="hasSuggestions && showSuggestions && !isControlDisabled"
                    role="listbox"
                    :aria-label="`${field.label} suggestions`"
                    class="border-fb-border bg-fb-surface text-fb-foreground z-40 max-h-56 overflow-y-auto rounded-[var(--radius-fb-card)] border p-1 shadow-md"
                >
                    <button
                        v-for="opt in filteredSuggestions"
                        :key="`${typeof opt.value}:${String(opt.value)}`"
                        type="button"
                        role="option"
                        :aria-selected="false"
                        :disabled="opt.disabled"
                        class="fb-touch-target hover:bg-fb-surface-muted focus-visible:ring-fb-ring flex w-full items-center rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-start text-sm disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2"
                        @mousedown.prevent="selectSuggestion(opt)"
                    >
                        <slot name="option" :option="opt" :selected="false">
                            <OptionTemplateRenderer :option="opt" :template="optionTemplate" />
                        </slot>
                    </button>

                    <RemoteOptionsFooter
                        v-if="isRemote"
                        :loading="remote.loading.value"
                        :loading-more="remote.loadingMore.value"
                        :error="remote.error.value"
                        :has-more="remote.hasMore.value"
                        :empty="filteredSuggestions.length === 0"
                        :count="filteredSuggestions.length"
                        :is-waiting="remote.isWaiting.value"
                        :waiting-placeholder="remote.waitingPlaceholder.value"
                        :has-loaded="remote.hasLoaded.value"
                        @retry="remote.retry"
                        @load-more="remote.loadMore"
                    />
                    <p
                        v-else-if="filteredSuggestions.length === 0"
                        class="text-fb-muted px-3 py-2 text-center text-xs"
                    >
                        No matching suggestions.
                    </p>
                </div>

                <p
                    v-if="maxTags > 0"
                    class="text-fb-muted text-end text-xs tabular-nums"
                >
                    {{ tags.length }} / {{ maxTags }} tags
                </p>
            </div>
        </template>
    </FieldWrapper>
</template>
