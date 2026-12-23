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
import { Head, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, shallowRef, useId, watch } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

interface ServerLocaleOption {
    code: string;
    endonym?: string;
    label?: string;
    dir?: TextDirection;
}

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
    activeLocale?: string | null;
    dir?: TextDirection | null;
    availableLocales?: ServerLocaleOption[] | null;
    rtlLocales?: string[] | null;
    overlay?: Record<string, string> | null;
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
    es: {
        dir: 'ltr',
        title: 'Solicitud de servicio',
        subtitle: 'Todos los márgenes y alineaciones usan propiedades CSS lógicas para admitir LTR y RTL.',
        nameLabel: 'Nombre completo',
        namePlaceholder: 'Sofía Morales',
        emailLabel: 'Correo electrónico',
        notesLabel: 'Contexto adicional',
        submitLabel: 'Enviar solicitud',
        submittedNotice: 'Envío de vista previa registrado en español (LTR).',
        dateLabel: 'Fecha formateada',
        amountLabel: 'Importe formateado',
    },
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
    if (props.availableLocales && props.availableLocales.length > 1) {
        const mapped: LocaleOption[] = [];
        for (const entry of props.availableLocales) {
            if (!isValidLocaleCode(entry.code)) {
                continue;
            }
            mapped.push({
                code: entry.code,
                endonym: entry.endonym ?? entry.label ?? entry.code,
            });
        }
        if (mapped.length > 1) {
            return mapped;
        }
    }
    const raw = props.i18n?.available ?? props.form?.i18n?.available;
    return raw && raw.length > 1 ? raw : [...DEFAULT_LOCALES];
});

const localeSummary = computed<string>(() =>
    availableLocales.value.map((option) => option.endonym).join(', '),
);

const initialLocale = computed<string>(() => {
    const candidate =
        props.activeLocale ?? props.i18n?.locale ?? props.form?.i18n?.locale ?? 'en';
    return isValidLocaleCode(candidate) ? candidate : 'en';
});

const activeLocale = shallowRef<string>(initialLocale.value);
const localeAnnouncement = shallowRef<string>('');
const isSwitchingLocale = shallowRef<boolean>(false);
const switchError = shallowRef<string | null>(null);
const sampleName = shallowRef<string>('');
const sampleEmail = shallowRef<string>('');
const sampleNotes = shallowRef<string>('');
const submitAnnouncement = shallowRef<string>('');
let disposed = false;
let activeLocaleRequestId = 0;

onBeforeUnmount(() => {
    disposed = true;
});

watch(
    () => props.activeLocale,
    (next) => {
        if (next && isValidLocaleCode(next)) {
            activeLocale.value = next;
            submitAnnouncement.value = '';
        }
    },
);

const activeOverlay = computed<Record<string, string> | null>(() => {
    if (!props.overlay) {
        return null;
    }
    if (props.activeLocale && activeLocale.value !== props.activeLocale) {
        return null;
    }
    return props.overlay;
});

const overlayEntries = computed<Array<[string, string]>>(() =>
    activeOverlay.value ? Object.entries(activeOverlay.value) : [],
);

const activeCopy = computed<LocalizedCopy>(() => {
    const custom = props.translations?.[activeLocale.value];
    const base = custom ?? DEFAULT_COPY[activeLocale.value] ?? ENGLISH_COPY;
    const overlay = activeOverlay.value;
    if (!overlay) {
        return base;
    }
    const formKey = props.form?.id ?? 'i18n-showcase-form';
    const prefix = `forms.${formKey}`;
    return {
        ...base,
        nameLabel: overlay[`${prefix}.fields.full_name.label`] ?? base.nameLabel,
        namePlaceholder:
            overlay[`${prefix}.fields.full_name.placeholder`] ?? base.namePlaceholder,
        emailLabel: overlay[`${prefix}.fields.email.label`] ?? base.emailLabel,
        notesLabel: overlay[`${prefix}.fields.message.label`] ?? base.notesLabel,
        submitLabel: overlay[`${prefix}.actions.submit.label`] ?? base.submitLabel,
    };
});

const activeDir = computed<TextDirection>(() => {
    if (
        props.activeLocale === activeLocale.value &&
        (props.dir === 'ltr' || props.dir === 'rtl')
    ) {
        return props.dir;
    }
    const serverOption = props.availableLocales?.find(
        (entry) => entry.code === activeLocale.value,
    );
    if (serverOption?.dir === 'ltr' || serverOption?.dir === 'rtl') {
        return serverOption.dir;
    }
    if (props.rtlLocales?.includes(activeLocale.value)) {
        return 'rtl';
    }
    if (
        props.i18n?.locale === activeLocale.value &&
        (props.i18n.dir === 'ltr' || props.i18n.dir === 'rtl')
    ) {
        return props.i18n.dir;
    }
    return activeCopy.value.dir;
});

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
            currency:
                activeLocale.value === 'fr' || activeLocale.value === 'es' ? 'EUR' : 'USD',
        }).format(12450.5);
    } catch {
        return '12450.50';
    }
});

function applyOverlayToNodes(
    nodes: FormSchema['schema'],
    overlay: Record<string, string>,
    prefix: string,
): FormSchema['schema'] {
    return nodes.map((node) => {
        if (node.nodeType === 'container') {
            return {
                ...node,
                children: applyOverlayToNodes(node.children, overlay, prefix),
            };
        }
        if (node.nodeType !== 'field') {
            return node;
        }
        const fieldBase = `${prefix}.fields.${node.name}`;
        const pathBase = `${prefix}.fields.${node.path}`;
        const nextLabel = overlay[`${fieldBase}.label`] ?? overlay[`${pathBase}.label`] ?? node.label;
        const nextPlaceholder =
            overlay[`${fieldBase}.placeholder`] ?? overlay[`${pathBase}.placeholder`] ?? node.placeholder;
        const nextOptions =
            node.options.length > 0
                ? node.options.map((opt) => {
                      const optKey = String(opt.value);
                      const translated =
                          overlay[`${fieldBase}.options.${optKey}`] ??
                          overlay[`${pathBase}.options.${optKey}`];
                      return translated !== undefined ? { ...opt, label: translated } : opt;
                  })
                : node.options;
        return {
            ...node,
            label: nextLabel,
            placeholder: nextPlaceholder,
            options: nextOptions,
        };
    });
}

const localizedFormSchema = computed<FormSchema | null>(() => {
    const schema = props.form;
    if (!schema) {
        return null;
    }
    const overlay = activeOverlay.value;
    if (!overlay) {
        return schema;
    }
    const prefix = `forms.${schema.id}`;
    return {
        ...schema,
        schema: applyOverlayToNodes(schema.schema, overlay, prefix),
        actions: {
            ...schema.actions,
            items: schema.actions.items.map((action) => {
                const translated =
                    overlay[`${prefix}.actions.${action.name}.label`] ??
                    (action.type === 'submit' ? overlay[`${prefix}.actions.submit.label`] : undefined);
                return translated !== undefined ? { ...action, label: translated } : action;
            }),
        },
    };
});

function handleLocaleChange(next: string): void {
    if (!isValidLocaleCode(next) || next === activeLocale.value) {
        return;
    }
    const previousLocale = activeLocale.value;
    switchError.value = null;
    activeLocale.value = next;
    submitAnnouncement.value = '';

    if (typeof window === 'undefined') {
        localeAnnouncement.value = `Active locale switched to ${next} (${activeDir.value.toUpperCase()})`;
        return;
    }

    activeLocaleRequestId += 1;
    const requestId = activeLocaleRequestId;
    isSwitchingLocale.value = true;
    router.get(
        window.location.pathname,
        { locale: next },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['form', 'activeLocale', 'dir', 'overlay'],
            onSuccess: () => {
                if (!disposed && requestId === activeLocaleRequestId) {
                    const resolved =
                        props.activeLocale && isValidLocaleCode(props.activeLocale)
                            ? props.activeLocale
                            : next;
                    activeLocale.value = resolved;
                    localeAnnouncement.value = `Active locale switched to ${resolved} (${activeDir.value.toUpperCase()})`;
                }
            },
            onError: () => {
                if (!disposed && requestId === activeLocaleRequestId) {
                    activeLocale.value = previousLocale;
                    switchError.value = `Could not load locale "${next}". Please try again.`;
                }
            },
            onFinish: () => {
                if (!disposed && requestId === activeLocaleRequestId) {
                    isSwitchingLocale.value = false;
                }
            },
        },
    );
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
                    Switch between {{ localeSummary }} via
                    <code class="font-mono text-xs">FormLocaleSwitcher</code> to inspect directional
                    mirroring and locale-aware number and date formatting.
                </p>
            </div>

            <FormLocaleSwitcher
                :locale="activeLocale"
                :available="availableLocales"
                :switching="isSwitchingLocale"
                label="Preview locale"
                :announcement="localeAnnouncement"
                @change="handleLocaleChange"
            />
        </header>

        <p
            v-if="switchError"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/50 bg-fb-danger/10 px-4 py-2.5 text-xs text-fb-foreground"
        >
            {{ switchError }}
        </p>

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
                <p class="text-xs font-medium text-slate-500 dark:text-slate-400" :lang="activeLocale">
                    {{ activeCopy.dateLabel }}
                </p>
                <p class="text-sm font-medium text-slate-900 dark:text-slate-100" :lang="activeLocale">
                    {{ formattedDate }}
                </p>
            </div>
            <div class="space-y-1">
                <p class="text-xs font-medium text-slate-500 dark:text-slate-400" :lang="activeLocale">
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
                v-if="localizedFormSchema"
                :schema="localizedFormSchema"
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

            <details
                v-if="overlayEntries.length > 0"
                class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-white p-3 text-xs dark:border-slate-800 dark:bg-slate-900"
            >
                <summary class="cursor-pointer font-medium text-slate-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:text-slate-300">
                    Active overlay strings ({{ overlayEntries.length }})
                </summary>
                <dl class="mt-2 divide-y divide-slate-100 dark:divide-slate-800">
                    <div
                        v-for="[key, value] in overlayEntries"
                        :key="key"
                        class="flex flex-wrap items-baseline justify-between gap-2 py-1.5"
                    >
                        <dt class="font-mono text-slate-600 dark:text-slate-400">{{ key }}</dt>
                        <dd class="font-medium text-slate-900 dark:text-slate-100">{{ value }}</dd>
                    </div>
                </dl>
            </details>
        </section>
    </div>
</template>
