<script setup lang="ts">
import { computed } from 'vue';
import { clampHeadingLevel, useHeadingLevel } from '../../../composables/context';
import { cn } from '../../../engine/cn';
import type { DisplaySchema } from '../../../types';

const props = defineProps<{
    node: DisplaySchema;
}>();

const inheritedLevel = useHeadingLevel();

const HEADING_CLASSES: Record<number, string> = {
    2: 'text-xl font-semibold tracking-tight',
    3: 'text-lg font-semibold tracking-tight',
    4: 'text-base font-semibold',
    5: 'text-sm font-semibold',
    6: 'text-sm font-medium',
};

const resolvedLevel = computed(() => {
    const raw = props.node.props.level;
    if (typeof raw === 'number' && Number.isFinite(raw)) {
        return clampHeadingLevel(raw);
    }
    return clampHeadingLevel(inheritedLevel.value);
});

const headingTag = computed(() => `h${resolvedLevel.value}`);

const headingText = computed(() => {
    const p = props.node.props;
    const raw = p.text ?? p.content ?? p.title ?? p.label;
    return typeof raw === 'string' ? raw : '';
});

const description = computed<string | null>(() => {
    const p = props.node.props;
    const raw = p.description ?? p.subtitle;
    return typeof raw === 'string' && raw.length > 0 ? raw : null;
});
</script>

<template>
    <div :data-form-field="node.path" class="space-y-1 text-start">
        <component
            :is="headingTag"
            :class="cn('text-fb-foreground max-w-[72ch]', HEADING_CLASSES[resolvedLevel] ?? HEADING_CLASSES[2])"
        >
            {{ headingText }}
        </component>
        <p v-if="description" class="text-fb-muted max-w-[72ch] text-sm leading-relaxed">
            {{ description }}
        </p>
    </div>
</template>
