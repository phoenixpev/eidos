<script setup lang="ts">
import {
    FormLocaleSwitcher,
    FormRenderer,
    isValidLocaleCode,
    type FormSchema,
    type I18nSchema,
    type LocaleOption,
    type TextDirection,
} from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { computed, shallowRef, useId } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

interface LocalizedCopy {
    dir: TextDirection;
    title: string;
    subtitle: string;
    nameLabel: string;
    namePlaceholder: string;
    emailLabel: string;
    notesLabel: string;
    submitLabel: string;
    submittedNotice: string;
    dateLabel: string;
    amountLabel: string;
}

const props = defineProps<{
    form?: FormSchema | null;
    i18n?: I18nSchema | null;
    translations?: Record<string, LocalizedCopy> | null;
}>();

const DEFAULT_LOCALES: readonly LocaleOption[] = [
    { code: 'en', endonym: 'English' },
    { code: 'fr', endonym: 'Français' },
    { code: 'ar', endonym: 'العربية' },
];

const ENGLISH_COPY: LocalizedCopy = {
    dir: 'ltr',
    title: 'Service request',
    subtitle: 'All spacing and alignment follow CSS logical properties for clean LTR/RTL mirroring.',
    nameLabel: 'Full name',
    namePlaceholder: 'Jordan Ellis',
    emailLabel: 'Email address',
    notesLabel: 'Additional context',
    submitLabel: 'Submit request',
    submittedNotice: 'Preview submission recorded in English (LTR).',
    dateLabel: 'Formatted date',
    amountLabel: 'Formatted amount',
};

const DEFAULT_COPY: Readonly<Record<string, LocalizedCopy>> = {
    en: ENGLISH_COPY,
    fr: {
        dir: 'ltr',
        title: 'Demande de service',
        subtitle: 'Les espacements et alignements utilisent des propriétés CSS logiques pour prendre en charge LTR et RTL.',
        nameLabel: 'Nom complet',
        namePlaceholder: 'Camille Laurent',
        emailLabel: 'Adresse e-mail',
        notesLabel: 'Contexte supplémentaire',
        submitLabel: 'Envoyer la demande',
        submittedNotice: 'Soumission d’aperçu enregistrée en français (LTR).',
        dateLabel: 'Date formatée',
        amountLabel: 'Montant formaté',
    },
    ar: {
        dir: 'rtl',
        title: 'طلب خدمة',
        subtitle: 'تتبع المسافات والمحاذاة خصائص CSS المنطقية لعكس الاتجاه بسلاسة من اليمين إلى اليسار.',
        nameLabel: 'الاسم الكامل',
        namePlaceholder: 'ليلى حسن',
        emailLabel: 'البريد الإلكتروني',
        notesLabel: 'تفاصيل إضافية',
        submitLabel: 'إرسال الطلب',
        submittedNotice: 'تم تسجيل الإرسال التجريبي باللغة العربية (RTL).',
        dateLabel: 'التاريخ المنسق',
        amountLabel: 'المبلغ المنسق',
    },
};

const idBase = useId();
const availableLocales = computed<LocaleOption[]>(() => {
    const raw = props.i18n?.available ?? props.form?.i18n?.available;
    return raw && raw.length > 1 ? raw : [...DEFAULT_LOCALES];
});

const initialLocale = computed<string>(() => {
    const candidate = props.i18n?.locale ?? props.form?.i18n?.locale ?? 'en';
    return isValidLocaleCode(candidate) ? candidate : 'en';
});

const activeLocale = shallowRef<string>(initialLocale.value);
const sampleName = shallowRef<string>('');
const sampleEmail = shallowRef<string>('');
const sampleNotes = shallowRef<string>('');
const submitAnnouncement = shallowRef<string>('');

const activeCopy = computed<LocalizedCopy>(() => {
    const custom = props.translations?.[activeLocale.value];
    if (custom) {
        return custom;
    }
    return DEFAULT_COPY[activeLocale.value] ?? ENGLISH_COPY;
});

const activeDir = computed<TextDirection>(() => activeCopy.value.dir);

const formattedDate = computed<string>(() => {
    try {
        return new Intl.DateTimeFormat(activeLocale.value, {
            dateStyle: 'long',
        }).format(new Date('2026-04-15T12:00:00Z'));
    } catch {
        return '2026-04-15';
    }
});

const formattedAmount = computed<string>(() => {
    try {
        return new Intl.NumberFormat(activeLocale.value, {
            style: 'currency',
            currency: activeLocale.value === 'fr' ? 'EUR' : 'USD',
        }).format(12450.5);
    } catch {
        return '12450.50';
    }
});

function handleLocaleChange(next: string): void {
    if (!isValidLocaleCode(next)) {
        return;
    }
    activeLocale.value = next;
    submitAnnouncement.value = '';
}

function handlePreviewSubmit(): void {
    submitAnnouncement.value = activeCopy.value.submittedNotice;
}
</script>

<template>
    <Head title="i18n & RTL" />

    <div class="space-y-8">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div class="space-y-2">
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                    i18n &amp; RTL
                </h1>
                <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                    Switch between English (LTR), French (LTR), and Arabic (RTL) via
                    <code class="font-mono text-xs">FormLocaleSwitcher</code> to inspect directional
                    mirroring and locale-aware number and date formatting.
                </p>
            </div>

            <FormLocaleSwitcher
                :locale="activeLocale"
                :available="availableLocales"
                label="Preview locale"
                :announcement="`Active locale switched to ${activeLocale} (${activeDir.toUpperCase()})`"
                @change="handleLocaleChange"
            />
        </header>

        <section
            aria-label="Locale formatting metadata"
            class="grid grid-cols-1 gap-4 rounded-lg border border-slate-200 bg-white p-5 sm:grid-cols-3 dark:border-slate-800 dark:bg-slate-900"
        >
            <div class="space-y-1">
                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">BCP 47 / direction</p>
                <p class="font-mono text-sm font-semibold text-slate-900 dark:text-slate-100">
                    {{ activeLocale }} · {{ activeDir.toUpperCase() }}
                </p>
            </div>
            <div class="space-y-1">
                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">
                    {{ activeCopy.dateLabel }}
                </p>
                <p class="text-sm font-medium text-slate-900 dark:text-slate-100" :lang="activeLocale">
                    {{ formattedDate }}
                </p>
            </div>
            <div class="space-y-1">
                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">
                    {{ activeCopy.amountLabel }}
                </p>
                <p
                    class="text-sm font-medium tabular-nums text-slate-900 dark:text-slate-100"
                    :lang="activeLocale"
                >
                    {{ formattedAmount }}
                </p>
            </div>
        </section>

        <section
            :lang="activeLocale"
            :dir="activeDir"
            aria-labelledby="i18n-preview-heading"
            class="space-y-5 rounded-lg border border-slate-200 bg-fb-surface p-5 text-start sm:p-6 dark:border-slate-800"
        >
            <div class="space-y-1 border-s-2 border-fb-primary ps-4">
                <h2
                    id="i18n-preview-heading"
                    class="text-lg font-semibold text-slate-900 dark:text-slate-100"
                >
                    {{ activeCopy.title }}
                </h2>
                <p class="text-sm text-slate-600 dark:text-slate-400">
                    {{ activeCopy.subtitle }}
                </p>
            </div>

            <FormRenderer
                v-if="props.form"
                :schema="props.form"
                :base-heading-level="3"
            />

            <form
                v-else
                class="grid grid-cols-1 gap-4 sm:grid-cols-2"
                @submit.prevent="handlePreviewSubmit"
            >
                <div class="space-y-1.5">
                    <label
                        :for="`${idBase}-name`"
                        class="block text-sm font-medium text-slate-900 dark:text-slate-100"
                    >
                        {{ activeCopy.nameLabel }}
                    </label>
                    <input
                        :id="`${idBase}-name`"
                        v-model="sampleName"
                        type="text"
                        :placeholder="activeCopy.namePlaceholder"
                        class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-white px-3 py-2 text-sm text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:bg-slate-900 dark:text-slate-100"
                    />
                </div>

                <div class="space-y-1.5">
                    <label
                        :for="`${idBase}-email`"
                        class="block text-sm font-medium text-slate-900 dark:text-slate-100"
                    >
                        {{ activeCopy.emailLabel }}
                    </label>
                    <input
                        :id="`${idBase}-email`"
                        v-model="sampleEmail"
                        type="email"
                        dir="ltr"
                        placeholder="name@example.org"
                        class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-white px-3 py-2 text-start text-sm text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:bg-slate-900 dark:text-slate-100"
                    />
                </div>

                <div class="space-y-1.5 sm:col-span-2">
                    <label
                        :for="`${idBase}-notes`"
                        class="block text-sm font-medium text-slate-900 dark:text-slate-100"
                    >
                        {{ activeCopy.notesLabel }}
                    </label>
                    <textarea
                        :id="`${idBase}-notes`"
                        v-model="sampleNotes"
                        rows="3"
                        class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-white px-3 py-2 text-sm text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:bg-slate-900 dark:text-slate-100"
                    />
                </div>

                <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                    <button
                        type="submit"
                        class="fb-touch-target rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2"
                    >
                        {{ activeCopy.submitLabel }}
                    </button>

                    <p
                        v-if="submitAnnouncement"
                        role="status"
                        aria-live="polite"
                        class="text-xs font-medium text-fb-success"
                    >
                        {{ submitAnnouncement }}
                    </p>
                </div>
            </form>
        </section>
    </div>
</template>
