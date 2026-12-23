<script setup lang="ts">
import { WhenVisible } from '@inertiajs/vue3';
import { CollapsibleContent, CollapsibleRoot, CollapsibleTrigger } from 'reka-ui';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue';
import { formFetch, isAbortError } from '../../engine/http';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import type { SchemaNode } from '../../types/schema';
import type { LazyNodeSchema } from '../../types/ux';

const {
    node,
    transport = 'auto',
    contextToken = '',
    locale = undefined,
    visible = true,
    forceLoad = false,
} = defineProps<{
    node: LazyNodeSchema;
    transport?: 'auto' | 'inertia' | 'http';
    contextToken?: string;
    locale?: string;
    visible?: boolean;
    forceLoad?: boolean;
}>();

const emit = defineEmits<{
    loaded: [payload: { node: SchemaNode; transport: 'inertia' | 'http'; ms: number }];
    error: [message: string];
}>();

const sentinelRef = useTemplateRef<HTMLElement>('sentinelEl');
const loadedNode = shallowRef<SchemaNode | null>(null);
const loading = shallowRef<boolean>(false);
const loadError = shallowRef<string | null>(null);
const expanded = shallowRef<boolean>(false);

let observer: IntersectionObserver | null = null;
let abortController: AbortController | null = null;

const resolvedTransport = computed<'inertia' | 'http'>(() => {
    if (transport === 'inertia') {
        return node.lazy.prop ? 'inertia' : 'http';
    }
    if (transport === 'http') {
        return 'http';
    }
    return node.lazy.prop ? 'inertia' : 'http';
});

const skeletonRows = computed<number>(() =>
    Math.min(6, Math.max(1, node.summary.fieldPaths.length || 2)),
);

const ariaLoadingLabel = computed<string>(() =>
    node.label ? `Loading ${node.label}` : 'Loading section',
);

function disconnectObserver(): void {
    if (observer) {
        observer.disconnect();
        observer = null;
    }
}

async function fetchHttpNode(): Promise<void> {
    if (loadedNode.value || loading.value || !visible) {
        return;
    }
    const endpoint = sanitizeSameOriginUrl(node.lazy.endpoint);
    if (!endpoint) {
        loadError.value = 'Invalid lazy section endpoint.';
        return;
    }

    abortController?.abort();
    const controller = new AbortController();
    abortController = controller;
    loading.value = true;
    loadError.value = null;
    const startedAt = typeof performance !== 'undefined' ? performance.now() : Date.now();

    try {
        const res = await formFetch<{ node: SchemaNode }>(endpoint, {
            method: 'GET',
            contextToken,
            locale,
            signal: controller.signal,
        });
        if (controller.signal.aborted) {
            return;
        }
        loadedNode.value = res.node;
        disconnectObserver();
        const elapsed =
            (typeof performance !== 'undefined' ? performance.now() : Date.now()) - startedAt;
        emit('loaded', {
            node: res.node,
            transport: 'http',
            ms: Math.max(0, Math.round(elapsed)),
        });
    } catch (err) {
        if (!isAbortError(err)) {
            const msg = err instanceof Error ? err.message : 'Unable to load section.';
            loadError.value = msg;
            emit('error', msg);
        }
    } finally {
        if (abortController === controller) {
            abortController = null;
        }
        loading.value = false;
    }
}

function setupObserver(): void {
    disconnectObserver();
    if (
        resolvedTransport.value !== 'http' ||
        node.lazy.trigger !== 'visible' ||
        !visible ||
        loadedNode.value !== null ||
        typeof IntersectionObserver === 'undefined'
    ) {
        return;
    }
    const target = sentinelRef.value;
    if (!target) {
        return;
    }
    const buffer = Math.max(0, Math.round(node.lazy.buffer));
    observer = new IntersectionObserver(
        (entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                void fetchHttpNode();
            }
        },
        { rootMargin: `${buffer}px` },
    );
    observer.observe(target);
}

watch(
    () => forceLoad,
    (shouldForce) => {
        if (shouldForce) {
            expanded.value = true;
            if (resolvedTransport.value === 'http') {
                void fetchHttpNode();
            }
        }
    },
    { immediate: true },
);

watch(
    () => visible,
    (isVisible) => {
        if (isVisible && node.lazy.trigger === 'visible' && resolvedTransport.value === 'http') {
            setupObserver();
        } else if (!isVisible) {
            disconnectObserver();
        }
    },
    { flush: 'post' },
);

function handleExpandChange(nextOpen: boolean): void {
    expanded.value = nextOpen;
    if (nextOpen && resolvedTransport.value === 'http' && !loadedNode.value) {
        void fetchHttpNode();
    }
}

onMounted(() => {
    if (node.lazy.trigger === 'visible' && resolvedTransport.value === 'http') {
        setupObserver();
    }
});

onBeforeUnmount(() => {
    disconnectObserver();
    abortController?.abort();
    abortController = null;
});
</script>

<template>
    <div
        v-if="visible"
        data-slot="lazy-node"
        :data-lazy-node="node.name"
        :data-lazy-transport="resolvedTransport"
    >
        <CollapsibleRoot
            v-if="node.lazy.trigger === 'expand'"
            :open="expanded"
            class="rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface"
            @update:open="handleExpandChange"
        >
            <CollapsibleTrigger
                class="fb-touch-target flex w-full items-center justify-between gap-2 px-4 py-3 text-start text-sm font-semibold text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            >
                <span>{{ node.label ?? node.name }}</span>
                <span
                    v-if="node.summary.errorCountHint > 0 && !loadedNode"
                    class="rounded-full bg-fb-danger px-2 py-0.5 text-xs font-medium text-fb-danger-foreground"
                >
                    {{ node.summary.errorCountHint }}
                </span>
            </CollapsibleTrigger>

            <CollapsibleContent class="border-t border-fb-border-subtle p-4">
                <slot v-if="loadedNode" :node="loadedNode" />
                <div
                    v-else-if="loadError"
                    role="alert"
                    class="flex flex-wrap items-center justify-between gap-2 text-sm text-fb-danger"
                >
                    <span>{{ loadError }}</span>
                    <button
                        type="button"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border px-3 py-1 text-xs font-medium text-fb-foreground"
                        @click="fetchHttpNode"
                    >
                        Retry
                    </button>
                </div>
                <div
                    v-else
                    aria-busy="true"
                    class="space-y-3"
                >
                    <span class="sr-only">{{ ariaLoadingLabel }}</span>
                    <div
                        v-for="row in skeletonRows"
                        :key="row"
                        class="h-10 rounded-[var(--radius-fb-input)] bg-fb-surface-muted motion-safe:animate-pulse"
                    />
                </div>
            </CollapsibleContent>
        </CollapsibleRoot>

        <WhenVisible
            v-else-if="resolvedTransport === 'inertia' && node.lazy.prop"
            :data="node.lazy.prop"
            :buffer="node.lazy.buffer"
            as="div"
        >
            <template #fallback>
                <div aria-busy="true" class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border-subtle p-4">
                    <span class="sr-only">{{ ariaLoadingLabel }}</span>
                    <div
                        v-for="row in skeletonRows"
                        :key="row"
                        class="h-10 rounded-[var(--radius-fb-input)] bg-fb-surface-muted motion-safe:animate-pulse"
                    />
                </div>
            </template>
            <template #default>
                <slot v-if="loadedNode" :node="loadedNode" />
                <slot v-else name="ready" />
            </template>
        </WhenVisible>

        <div v-else ref="sentinelEl">
            <slot v-if="loadedNode" :node="loadedNode" />
            <div
                v-else-if="loadError"
                role="alert"
                class="flex flex-wrap items-center justify-between gap-2 rounded-[var(--radius-fb-card)] border border-fb-danger p-4 text-sm text-fb-danger"
            >
                <span>{{ loadError }}</span>
                <button
                    type="button"
                    class="rounded-[var(--radius-fb-input)] border border-fb-border px-3 py-1 text-xs font-medium text-fb-foreground"
                    @click="fetchHttpNode"
                >
                    Retry
                </button>
            </div>
            <div
                v-else
                aria-busy="true"
                class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border-subtle p-4"
            >
                <span class="sr-only">{{ ariaLoadingLabel }}</span>
                <div
                    v-for="row in skeletonRows"
                    :key="row"
                    class="h-10 rounded-[var(--radius-fb-input)] bg-fb-surface-muted motion-safe:animate-pulse"
                />
            </div>
        </div>
    </div>
</template>
