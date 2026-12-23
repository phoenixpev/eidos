<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    ChevronRight,
    ExternalLink,
    FileCheck2,
    FileText,
    Folder,
    GitBranch,
    Globe,
    Home,
    Layers,
    LayoutGrid,
    ListChecks,
    Menu,
    Moon,
    PanelRightOpen,
    Repeat,
    Save,
    Settings,
    SlidersHorizontal,
    Sparkles,
    Star,
    Sun,
    Users,
    X,
} from '@lucide/vue';
import {
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
} from 'reka-ui';
import { computed, shallowRef, useId, watch, type Component } from 'vue';
import { useDemoTheme } from '../composables/useDemoTheme';
import type { DemoSharedProps } from '../types/demo';

interface NavEntry {
    label: string;
    href: string;
    icon: Component;
}

const NAV_ITEMS: readonly NavEntry[] = [
    { label: 'Overview', href: '/', icon: Home },
    { label: 'Kitchen sink', href: '/demo/kitchen-sink', icon: LayoutGrid },
    { label: 'Conditions & remote', href: '/demo/conditions-and-remote', icon: GitBranch },
    { label: 'Multi-step wizard', href: '/demo/wizard', icon: ListChecks },
    { label: 'Validation modes', href: '/demo/validation-modes', icon: FileCheck2 },
    { label: 'Modals & slide-overs', href: '/demo/modals', icon: PanelRightOpen },
    { label: 'Drafts & autosave', href: '/demo/drafts-and-autosave', icon: Save },
    { label: 'Repeaters', href: '/demo/repeaters', icon: Repeat },
    { label: 'View & freeform', href: '/demo/view-and-freeform', icon: Layers },
    { label: 'Workflows', href: '/demo/workflows', icon: Users },
    { label: 'Extensibility', href: '/demo/extensibility', icon: Sparkles },
    { label: 'Plugins', href: '/demo/plugins', icon: SlidersHorizontal },
];

const WAVE_4F_NAV_ITEMS: readonly NavEntry[] = [
    { label: 'Task list & review', href: '/demo/task-list', icon: ListChecks },
    { label: 'Embeddable forms', href: '/demo/embed', icon: ExternalLink },
    { label: 'Branding', href: '/demo/branding', icon: Star },
    { label: 'i18n & RTL', href: '/demo/i18n', icon: Globe },
    { label: 'Headless core', href: '/demo/headless', icon: Layers },
    { label: 'Analytics', href: '/demo/analytics', icon: FileText },
    { label: 'Dev tooling', href: '/demo/dev-tooling', icon: Settings },
    { label: 'AI assist', href: '/demo/ai-assist', icon: Sparkles },
    { label: 'Inbox & lifecycle', href: '/demo/inbox', icon: Folder },
];

const ALL_NAV_ITEMS: readonly NavEntry[] = [...NAV_ITEMS, ...WAVE_4F_NAV_ITEMS];

const page = usePage<DemoSharedProps>();
const { isDark, toggleDark } = useDemoTheme();

const mobileMenuOpen = shallowRef<boolean>(false);
const dismissedFlashKey = shallowRef<string | null>(null);
const mobileDrawerId = useId();

const currentPath = computed<string>(() => {
    const raw = page.url ?? '/';
    const clean = raw.split('?')[0] ?? '/';
    return clean.length > 1 && clean.endsWith('/') ? clean.slice(0, -1) : clean;
});

const activeNavLabel = computed<string>(() => {
    const found = ALL_NAV_ITEMS.find((item) => isRouteActive(item.href));
    return found?.label ?? 'Demo';
});

const demoUser = computed(() => page.props.demoUser ?? null);

const flashPayload = computed(() => page.props.flash?.formBuilder ?? null);

const flashKey = computed<string | null>(() => {
    const flash = flashPayload.value;
    if (!flash?.message) {
        return null;
    }
    return `${flash.formId}:${flash.postSubmit ?? ''}:${flash.contextToken ?? ''}:${flash.message}`;
});

const visibleFlashMessage = computed<string | null>(() => {
    if (!flashPayload.value?.message || !flashKey.value) {
        return null;
    }
    if (dismissedFlashKey.value === flashKey.value) {
        return null;
    }
    return flashPayload.value.message;
});

function isRouteActive(href: string): boolean {
    if (href === '/') {
        return currentPath.value === '/';
    }
    return currentPath.value === href || currentPath.value.startsWith(`${href}/`);
}

function dismissFlash(): void {
    dismissedFlashKey.value = flashKey.value;
}

function closeMobileMenu(): void {
    mobileMenuOpen.value = false;
}

watch(currentPath, () => {
    mobileMenuOpen.value = false;
});

watch(flashKey, (nextKey, prevKey) => {
    if (nextKey && nextKey !== prevKey) {
        dismissedFlashKey.value = null;
    }
});
</script>

<template>
    <div class="min-h-screen bg-slate-50 text-slate-900 dark:bg-slate-950 dark:text-slate-100 print:bg-white print:text-black">
        <a
            href="#demo-main-content"
            class="sr-only focus:not-sr-only focus:fixed focus:start-4 focus:top-4 focus:z-50 focus:rounded-md focus:bg-fb-primary focus:px-4 focus:py-2 focus:text-sm focus:font-medium focus:text-fb-primary-foreground focus:shadow-lg focus:outline-none focus:ring-2 focus:ring-fb-ring focus:ring-offset-2 print:hidden"
        >
            Skip to main content
        </a>

        <div class="flex min-h-screen">
            <!-- Mobile navigation drawer (Reka UI dialog: focus trap, Escape dismiss, trigger focus restore) -->
            <DialogRoot v-model:open="mobileMenuOpen">
                <DialogPortal>
                    <DialogOverlay
                        class="fixed inset-0 z-40 bg-slate-950/50 backdrop-blur-[1px] lg:hidden print:hidden"
                    />
                    <DialogContent
                        :id="mobileDrawerId"
                        class="fixed inset-y-0 start-0 z-50 flex w-72 max-w-[85vw] flex-col border-e border-slate-200 bg-white focus:outline-none lg:hidden dark:border-slate-800 dark:bg-slate-900 print:hidden"
                    >
                        <DialogTitle class="sr-only">Demo navigation</DialogTitle>
                        <DialogDescription class="sr-only">
                            Browse eidos/laravel-forms demo showcase pages.
                        </DialogDescription>

                        <div class="flex h-14 items-center justify-between border-b border-slate-200 px-4 dark:border-slate-800">
                            <Link
                                href="/"
                                class="text-sm font-semibold tracking-tight text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:text-slate-100"
                                @click="closeMobileMenu"
                            >
                                eidos/laravel-forms
                            </Link>
                            <button
                                type="button"
                                aria-label="Close navigation menu"
                                class="inline-flex size-8 items-center justify-center rounded-md text-slate-500 hover:bg-slate-100 hover:text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-100"
                                @click="closeMobileMenu"
                            >
                                <X class="size-4" aria-hidden="true" />
                            </button>
                        </div>
                        <nav aria-label="Showcases" class="flex-1 overflow-y-auto px-2 pt-4 pb-24">
                            <ul class="space-y-0.5">
                                <li v-for="item in NAV_ITEMS" :key="item.href">
                                    <Link
                                        :href="item.href"
                                        :aria-current="isRouteActive(item.href) ? 'page' : undefined"
                                        class="flex items-center gap-2.5 border-s-2 px-3 py-2 text-sm motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring"
                                        :class="
                                            isRouteActive(item.href)
                                                ? 'border-fb-primary bg-fb-primary/8 font-medium text-fb-primary'
                                                : 'border-transparent text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-800/70 dark:hover:text-slate-100'
                                        "
                                        @click="closeMobileMenu"
                                    >
                                        <component :is="item.icon" class="size-4 shrink-0" aria-hidden="true" />
                                        <span>{{ item.label }}</span>
                                    </Link>
                                </li>
                            </ul>

                            <p
                                id="mobile-wave-4f-nav-label"
                                class="mt-5 px-3 pb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400"
                            >
                                Wave 4F
                            </p>
                            <ul aria-labelledby="mobile-wave-4f-nav-label" class="space-y-0.5">
                                <li v-for="item in WAVE_4F_NAV_ITEMS" :key="item.href">
                                    <Link
                                        :href="item.href"
                                        :aria-current="isRouteActive(item.href) ? 'page' : undefined"
                                        class="flex items-center gap-2.5 border-s-2 px-3 py-2 text-sm motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring"
                                        :class="
                                            isRouteActive(item.href)
                                                ? 'border-fb-primary bg-fb-primary/8 font-medium text-fb-primary'
                                                : 'border-transparent text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-800/70 dark:hover:text-slate-100'
                                        "
                                        @click="closeMobileMenu"
                                    >
                                        <component :is="item.icon" class="size-4 shrink-0" aria-hidden="true" />
                                        <span>{{ item.label }}</span>
                                    </Link>
                                </li>
                            </ul>
                        </nav>
                    </DialogContent>
                </DialogPortal>
            </DialogRoot>

            <!-- Desktop sidebar rail -->
            <aside
                class="hidden lg:flex lg:w-64 lg:shrink-0 lg:flex-col lg:border-e lg:border-slate-200 lg:bg-white lg:pb-24 dark:lg:border-slate-800 dark:lg:bg-slate-900 print:hidden"
            >
                <div class="flex h-14 items-center border-b border-slate-200 px-5 dark:border-slate-800">
                    <Link
                        href="/"
                        class="flex items-baseline gap-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    >
                        <span class="text-sm font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                            eidos/laravel-forms
                        </span>
                        <span class="text-xs text-slate-500 dark:text-slate-400">v1 demo</span>
                    </Link>
                </div>

                <nav aria-label="Showcases" class="flex-1 overflow-y-auto px-2 py-4">
                    <ul class="space-y-0.5">
                        <li v-for="item in NAV_ITEMS" :key="item.href">
                            <Link
                                :href="item.href"
                                :aria-current="isRouteActive(item.href) ? 'page' : undefined"
                                class="flex items-center gap-2.5 border-s-2 px-3 py-2 text-sm motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring"
                                :class="
                                    isRouteActive(item.href)
                                        ? 'border-fb-primary bg-fb-primary/8 font-medium text-fb-primary'
                                        : 'border-transparent text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-800/70 dark:hover:text-slate-100'
                                "
                            >
                                <component :is="item.icon" class="size-4 shrink-0" aria-hidden="true" />
                                <span>{{ item.label }}</span>
                            </Link>
                        </li>
                    </ul>

                    <p
                        id="desktop-wave-4f-nav-label"
                        class="mt-5 px-3 pb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400"
                    >
                        Wave 4F
                    </p>
                    <ul aria-labelledby="desktop-wave-4f-nav-label" class="space-y-0.5">
                        <li v-for="item in WAVE_4F_NAV_ITEMS" :key="item.href">
                            <Link
                                :href="item.href"
                                :aria-current="isRouteActive(item.href) ? 'page' : undefined"
                                class="flex items-center gap-2.5 border-s-2 px-3 py-2 text-sm motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring"
                                :class="
                                    isRouteActive(item.href)
                                        ? 'border-fb-primary bg-fb-primary/8 font-medium text-fb-primary'
                                        : 'border-transparent text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-800/70 dark:hover:text-slate-100'
                                "
                            >
                                <component :is="item.icon" class="size-4 shrink-0" aria-hidden="true" />
                                <span>{{ item.label }}</span>
                            </Link>
                        </li>
                    </ul>
                </nav>

                <div
                    v-if="demoUser"
                    class="border-t border-slate-200 px-5 py-3.5 text-xs dark:border-slate-800"
                >
                    <p class="truncate font-medium text-slate-900 dark:text-slate-100">
                        {{ demoUser.name }}
                    </p>
                    <p class="truncate text-slate-500 dark:text-slate-400">
                        {{ demoUser.email }}
                    </p>
                </div>
            </aside>

            <!-- Main column -->
            <div class="flex min-w-0 flex-1 flex-col">
                <header
                    class="sticky top-0 z-20 flex h-14 items-center justify-between gap-4 border-b border-slate-200 bg-white/95 px-4 backdrop-blur-xs sm:px-6 lg:px-8 dark:border-slate-800 dark:bg-slate-900/95 print:hidden"
                >
                    <div class="flex min-w-0 items-center gap-3">
                        <button
                            type="button"
                            aria-label="Open navigation menu"
                            :aria-expanded="mobileMenuOpen"
                            :aria-controls="mobileDrawerId"
                            class="inline-flex size-9 items-center justify-center rounded-md border border-slate-200 text-slate-600 hover:bg-slate-100 hover:text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring lg:hidden dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                            @click="mobileMenuOpen = true"
                        >
                            <Menu class="size-4" aria-hidden="true" />
                        </button>

                        <div class="flex min-w-0 items-center gap-1.5 text-sm">
                            <span class="hidden text-slate-500 sm:inline dark:text-slate-400">Demo</span>
                            <ChevronRight
                                class="hidden size-3.5 text-slate-400 rtl:rotate-180 sm:inline dark:text-slate-500"
                                aria-hidden="true"
                            />
                            <span class="truncate font-medium text-slate-900 dark:text-slate-100">
                                {{ activeNavLabel }}
                            </span>
                        </div>
                    </div>

                    <div class="flex shrink-0 items-center gap-3">
                        <div v-if="demoUser" class="hidden text-end text-xs sm:block lg:hidden">
                            <p class="font-medium text-slate-900 dark:text-slate-100">{{ demoUser.name }}</p>
                            <p class="text-slate-500 dark:text-slate-400">{{ demoUser.email }}</p>
                        </div>

                        <button
                            type="button"
                            :aria-pressed="isDark"
                            :aria-label="isDark ? 'Switch to light mode' : 'Switch to dark mode'"
                            class="inline-flex items-center gap-1.5 rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700"
                            @click="toggleDark"
                        >
                            <Sun v-if="isDark" class="size-3.5" aria-hidden="true" />
                            <Moon v-else class="size-3.5" aria-hidden="true" />
                            <span>{{ isDark ? 'Light' : 'Dark' }}</span>
                        </button>
                    </div>
                </header>

                <main
                    id="demo-main-content"
                    tabindex="-1"
                    class="mx-auto w-full max-w-6xl flex-1 px-4 pt-8 pb-24 focus:outline-none sm:px-6 lg:px-8 print:max-w-none print:px-0 print:py-0"
                >
                    <div
                        v-if="visibleFlashMessage"
                        role="status"
                        aria-live="polite"
                        class="mb-6 flex items-start justify-between gap-3 rounded-lg border border-fb-success/35 bg-fb-success/10 px-4 py-3 text-sm text-slate-900 dark:text-slate-100 print:hidden"
                    >
                        <p class="font-medium">{{ visibleFlashMessage }}</p>
                        <button
                            type="button"
                            aria-label="Dismiss notification"
                            class="inline-flex size-6 shrink-0 items-center justify-center rounded text-slate-600 hover:bg-slate-900/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:text-slate-300 dark:hover:bg-white/10"
                            @click="dismissFlash"
                        >
                            <X class="size-3.5" aria-hidden="true" />
                        </button>
                    </div>

                    <slot />
                </main>
            </div>
        </div>
    </div>
</template>
