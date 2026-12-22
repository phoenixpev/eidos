<script setup lang="ts">
import { computed, onMounted, shallowRef, type CSSProperties } from 'vue';
import { cn } from '../../engine/cn';

const props = withDefaults(
    defineProps<{
        height?: string | number;
        loadingLabel?: string;
        id?: string;
        skeletonClass?: string;
    }>(),
    {
        height: undefined,
        loadingLabel: 'Loading...',
        id: undefined,
        skeletonClass: undefined,
    },
);

const isMounted = shallowRef(false);

onMounted(() => {
    isMounted.value = true;
});

const skeletonStyle = computed<CSSProperties | undefined>(() => {
    if (props.height === undefined || props.height === '') {
        return undefined;
    }
    const resolved =
        typeof props.height === 'number' && Number.isFinite(props.height)
            ? `${props.height}px`
            : String(props.height);
    return { minHeight: resolved };
});
</script>

<template>
    <div :id="id" class="w-full">
        <div
            v-if="!isMounted"
            data-state="loading"
            data-slot="client-only-skeleton"
            role="status"
            aria-busy="true"
            :style="skeletonStyle"
            :class="
                cn(
                    'bg-fb-surface-muted border-fb-border-subtle flex w-full items-center justify-center rounded-[var(--radius-fb-input)] border p-3 motion-safe:animate-pulse',
                    skeletonClass,
                )
            "
        >
            <slot name="fallback">
                <span class="sr-only">{{ loadingLabel }}</span>
            </slot>
        </div>
        <slot v-else />
    </div>
</template>
