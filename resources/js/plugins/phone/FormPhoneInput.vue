<script setup lang="ts">
import {
    ComboboxContent,
    ComboboxEmpty,
    ComboboxGroup,
    ComboboxInput,
    ComboboxItem,
    ComboboxItemIndicator,
    ComboboxLabel,
    ComboboxPortal,
    ComboboxRoot,
    ComboboxViewport,
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, inject, nextTick, shallowRef, useTemplateRef, type InjectionKey } from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import type { PhoneConfig, PhoneWireValue } from '../../types/fields-additional';
import type { FieldComponentProps, FieldSchema } from '../../types/schema';
import type { LocalizedCountryOption } from './phoneMetadata';
import { usePhoneInput } from './usePhoneInput';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

type PhoneModelValue = PhoneWireValue | string | null;

const props = defineProps<FieldComponentProps<PhoneModelValue>>();

const emit = defineEmits<{
    'update:modelValue': [value: PhoneWireValue | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);

function readPhoneConfig(field: FieldSchema): PhoneConfig {
    const raw =
        (field.props.phone as Partial<PhoneConfig> | undefined) ??
        (field as FieldSchema & { phone?: Partial<PhoneConfig> }).phone;
    return {
        defaultCountry: typeof raw?.defaultCountry === 'string' ? raw.defaultCountry : 'GB',
        countries: Array.isArray(raw?.countries) ? raw.countries : null,
        excludeCountries: Array.isArray(raw?.excludeCountries) ? raw.excludeCountries : null,
        preferredCountries: Array.isArray(raw?.preferredCountries) ? raw.preferredCountries : [],
        displayFormat: raw?.displayFormat === 'national' ? 'national' : 'international',
        showCountryPicker: raw?.showCountryPicker !== false,
        extensionPath: typeof raw?.extensionPath === 'string' ? raw.extensionPath : null,
        defaultCountryFrom:
            typeof raw?.defaultCountryFrom === 'string' ? raw.defaultCountryFrom : null,
        flags: raw?.flags === 'iso' || raw?.flags === 'icon' ? raw.flags : 'emoji',
        clientMetadata: raw?.clientMetadata === 'max' ? 'max' : 'min',
    };
}

const config = computed<PhoneConfig>(() => readPhoneConfig(props.field));
const isViewMode = computed(() => runtime?.schema.value.mode === 'view');
const isControlDisabled = computed(() => props.disabled || props.readonly);
const labelId = computed(() => `${props.id}-label`);
const exampleId = computed(() => `${props.id}-example`);
const softWarningId = computed(() => `${props.id}-phone-warning`);

const pickerOpen = shallowRef(false);
const countrySearch = shallowRef('');
const telInputRef = useTemplateRef<HTMLInputElement>('telInputEl');

const phone = usePhoneInput({
    fieldPath: props.field.path,
    defaultCountry: () => config.value.defaultCountry,
    defaultCountryFrom: () => config.value.defaultCountryFrom,
    countries: () => config.value.countries,
    excludeCountries: () => config.value.excludeCountries,
    preferredCountries: () => config.value.preferredCountries,
    displayFormat: () => config.value.displayFormat,
    clientMetadata: () => config.value.clientMetadata,
    extensionPath: () => config.value.extensionPath,
    locale: () => {
        const raw = props.field.props.locale;
        return typeof raw === 'string' && raw.length > 0 ? raw : undefined;
    },
    modelValue: () => props.modelValue,
    onUpdateModelValue: (next) => {
        emit('update:modelValue', next);
    },
});

const triggerAccessibleName = computed<string>(() => {
    const meta = phone.selectedCountryMeta.value;
    if (!meta) {
        return 'Country code';
    }
    return `Country code: ${meta.name} +${meta.dialCode}`;
});

const showSoftWarning = computed<boolean>(
    () => props.errors.length === 0 && phone.softWarning.value !== null,
);

const filteredPreferred = computed<LocalizedCountryOption[]>(() => {
    const term = countrySearch.value.trim().toLowerCase();
    if (term === '') {
        return phone.preferredCountryOptions.value;
    }
    return phone.preferredCountryOptions.value.filter((entry) => entry.searchText.includes(term));
});

const filteredOther = computed<LocalizedCountryOption[]>(() => {
    const term = countrySearch.value.trim().toLowerCase();
    if (term === '') {
        return phone.otherCountryOptions.value;
    }
    return phone.otherCountryOptions.value.filter((entry) => entry.searchText.includes(term));
});

const showGroupSeparator = computed<boolean>(
    () => filteredPreferred.value.length > 0 && filteredOther.value.length > 0,
);

const viewDisplayText = computed<string>(() => {
    const formatted = phone.formatForDisplay(props.modelValue);
    return formatted || (props.field.emptyDisplay ?? '—');
});

function mergeDescribedBy(base: string | undefined): string | undefined {
    const ids: string[] = [];
    if (base) {
        ids.push(base);
    }
    if (phone.displayExample.value) {
        ids.push(exampleId.value);
    }
    if (showSoftWarning.value) {
        ids.push(softWarningId.value);
    }
    return ids.length > 0 ? ids.join(' ') : undefined;
}

function handleCountrySelect(nextIso: unknown): void {
    if (typeof nextIso !== 'string' || nextIso.length !== 2) {
        return;
    }
    phone.setCountry(nextIso, { announce: true, userInitiated: true });
    pickerOpen.value = false;
    countrySearch.value = '';
    void nextTick(() => telInputRef.value?.focus());
}

function handleInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    phone.setInput(target.value);
}

function handlePaste(event: ClipboardEvent): void {
    if (isControlDisabled.value) {
        return;
    }
    phone.onPaste(event);
}

function handleBlur(event: FocusEvent): void {
    phone.onBlur();
    emit('blur', event);
}
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <span
                v-if="isViewMode"
                data-slot="phone-view"
                class="text-fb-foreground text-sm tabular-nums"
            >
                {{ viewDisplayText }}
            </span>

            <div v-else class="w-full space-y-1">
                <div
                    role="group"
                    :aria-labelledby="labelId"
                    data-slot="phone-group"
                    class="flex items-stretch gap-2"
                >
                    <template v-if="config.showCountryPicker">
                        <input
                            type="hidden"
                            :name="`${field.path}[country]`"
                            autocomplete="tel-country-code"
                            :value="phone.selectedCountryMeta.value ? `+${phone.selectedCountryMeta.value.dialCode}` : ''"
                        />

                        <PopoverRoot v-model:open="pickerOpen">
                            <PopoverTrigger as-child>
                                <button
                                    type="button"
                                    :disabled="isControlDisabled"
                                    :aria-label="triggerAccessibleName"
                                    :aria-expanded="pickerOpen"
                                    aria-haspopup="dialog"
                                    data-slot="phone-country-trigger"
                                    class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex shrink-0 items-center gap-1.5 rounded-[var(--radius-fb-input)] border px-2.5 text-sm font-medium disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                                >
                                    <span
                                        v-if="config.flags === 'emoji' && phone.selectedCountryMeta.value?.flagEmoji"
                                        aria-hidden="true"
                                        class="text-base leading-none"
                                    >
                                        {{ phone.selectedCountryMeta.value.flagEmoji }}
                                    </span>
                                    <span class="text-xs font-semibold tracking-wide">
                                        {{ phone.country.value }}
                                    </span>
                                    <span
                                        v-if="phone.selectedCountryMeta.value"
                                        class="text-fb-muted text-xs tabular-nums"
                                    >
                                        +{{ phone.selectedCountryMeta.value.dialCode }}
                                    </span>
                                    <svg
                                        aria-hidden="true"
                                        class="text-fb-muted size-3.5"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="2"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                    >
                                        <path d="m6 9 6 6 6-6" />
                                    </svg>
                                </button>
                            </PopoverTrigger>

                            <PopoverPortal>
                                <PopoverContent
                                    align="start"
                                    :side-offset="4"
                                    class="border-fb-border bg-fb-surface text-fb-foreground w-72 max-w-[calc(100vw-2rem)] overflow-hidden rounded-[var(--radius-fb-card)] border shadow-md"
                                    :style="{ zIndex: 48 + Math.max(0, modalDepth - 1) * 10 }"
                                >
                                    <ComboboxRoot
                                        :model-value="phone.country.value"
                                        :open="true"
                                        :ignore-filter="true"
                                        @update:model-value="handleCountrySelect"
                                    >
                                        <div class="border-fb-border-subtle border-b p-2">
                                            <ComboboxInput
                                                v-model="countrySearch"
                                                type="search"
                                                aria-label="Search country"
                                                placeholder="Search country or code…"
                                                class="border-fb-border bg-fb-surface text-fb-foreground placeholder:text-fb-muted focus-visible:ring-fb-ring w-full rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2"
                                            />
                                        </div>

                                        <ComboboxContent
                                            position="inline"
                                            class="max-h-64 overflow-hidden"
                                        >
                                            <ComboboxViewport class="max-h-64 overflow-y-auto p-1">
                                                <ComboboxEmpty
                                                    v-if="filteredPreferred.length === 0 && filteredOther.length === 0"
                                                    class="text-fb-muted px-3 py-2 text-center text-xs"
                                                >
                                                    No matching country.
                                                </ComboboxEmpty>

                                                <ComboboxGroup v-if="filteredPreferred.length > 0">
                                                    <ComboboxLabel class="text-fb-muted px-2 py-1 text-xs font-medium">
                                                        Preferred
                                                    </ComboboxLabel>
                                                    <ComboboxItem
                                                        v-for="item in filteredPreferred"
                                                        :key="`pref-${item.iso}`"
                                                        :value="item.iso"
                                                        :text-value="`${item.name} ${item.iso} +${item.dialCode}`"
                                                        role="option"
                                                        class="fb-touch-target data-[highlighted]:bg-fb-surface-muted data-[state=checked]:text-fb-primary relative flex cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] py-1.5 ps-2 pe-7 text-sm outline-none select-none"
                                                    >
                                                        <span
                                                            v-if="config.flags === 'emoji' && item.flagEmoji"
                                                            aria-hidden="true"
                                                            class="text-base leading-none"
                                                        >
                                                            {{ item.flagEmoji }}
                                                        </span>
                                                        <span class="text-fb-muted w-6 shrink-0 text-xs font-semibold">
                                                            {{ item.iso }}
                                                        </span>
                                                        <span class="min-w-0 flex-1 truncate">
                                                            {{ item.name }}
                                                        </span>
                                                        <span class="text-fb-muted shrink-0 text-xs tabular-nums">
                                                            +{{ item.dialCode }}
                                                        </span>
                                                        <ComboboxItemIndicator
                                                            aria-hidden="true"
                                                            class="text-fb-primary absolute end-2 inline-flex items-center"
                                                        >
                                                            <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                                <path d="M20 6 9 17l-5-5" />
                                                            </svg>
                                                        </ComboboxItemIndicator>
                                                    </ComboboxItem>
                                                </ComboboxGroup>

                                                <div
                                                    v-if="showGroupSeparator"
                                                    role="separator"
                                                    class="bg-fb-border-subtle my-1 h-px"
                                                />

                                                <ComboboxGroup v-if="filteredOther.length > 0">
                                                    <ComboboxItem
                                                        v-for="item in filteredOther"
                                                        :key="item.iso"
                                                        :value="item.iso"
                                                        :text-value="`${item.name} ${item.iso} +${item.dialCode}`"
                                                        role="option"
                                                        class="fb-touch-target data-[highlighted]:bg-fb-surface-muted data-[state=checked]:text-fb-primary relative flex cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] py-1.5 ps-2 pe-7 text-sm outline-none select-none"
                                                    >
                                                        <span
                                                            v-if="config.flags === 'emoji' && item.flagEmoji"
                                                            aria-hidden="true"
                                                            class="text-base leading-none"
                                                        >
                                                            {{ item.flagEmoji }}
                                                        </span>
                                                        <span class="text-fb-muted w-6 shrink-0 text-xs font-semibold">
                                                            {{ item.iso }}
                                                        </span>
                                                        <span class="min-w-0 flex-1 truncate">
                                                            {{ item.name }}
                                                        </span>
                                                        <span class="text-fb-muted shrink-0 text-xs tabular-nums">
                                                            +{{ item.dialCode }}
                                                        </span>
                                                        <ComboboxItemIndicator
                                                            aria-hidden="true"
                                                            class="text-fb-primary absolute end-2 inline-flex items-center"
                                                        >
                                                            <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                                <path d="M20 6 9 17l-5-5" />
                                                            </svg>
                                                        </ComboboxItemIndicator>
                                                    </ComboboxItem>
                                                </ComboboxGroup>
                                            </ComboboxViewport>
                                        </ComboboxContent>
                                    </ComboboxRoot>
                                </PopoverContent>
                            </PopoverPortal>
                        </PopoverRoot>
                    </template>

                    <input
                        :id="id"
                        ref="telInputEl"
                        :name="`${field.path}[input]`"
                        type="tel"
                        inputmode="tel"
                        :autocomplete="config.showCountryPicker ? 'tel-national' : 'tel'"
                        :value="phone.input.value"
                        :placeholder="field.placeholder ?? (phone.displayExample.value || undefined)"
                        :disabled="disabled"
                        :readonly="readonly"
                        :required="required"
                        :aria-describedby="mergeDescribedBy(describedBy)"
                        :aria-invalid="invalid"
                        :aria-required="ariaRequired"
                        data-slot="field-input"
                        :class="cn(inputClasses, 'min-w-0 flex-1 tabular-nums')"
                        @input="handleInput"
                        @paste="handlePaste"
                        @blur="handleBlur"
                        @focus="emit('focus', $event)"
                    />
                </div>

                <p v-if="phone.displayExample.value" :id="exampleId" class="text-fb-muted text-xs">
                    e.g. {{ phone.displayExample.value }}
                </p>

                <p
                    v-if="showSoftWarning"
                    :id="softWarningId"
                    data-state="warning"
                    class="text-fb-warning text-xs"
                >
                    {{ phone.softWarning.value }}
                </p>

                <span
                    class="sr-only"
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                    data-slot="phone-announcement"
                >
                    {{ phone.announcement.value }}
                </span>
            </div>
        </template>
    </FieldWrapper>
</template>
