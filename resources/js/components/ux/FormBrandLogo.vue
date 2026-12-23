<script setup lang="ts">
import { computed } from 'vue';
import { validateSafeLogoUrl } from '../../composables/useBranding';
import type { BrandLogo } from '../../types/ux';

const MAX_HEIGHT_PX = 80;

const {
    logo,
    aboveFold = false,
} = defineProps<{
    logo: BrandLogo | null | undefined;
    aboveFold?: boolean;
}>();

const safeSrc = computed<string | null>(() => validateSafeLogoUrl(logo?.url));
const clampedHeight = computed<number>(() => {
    const raw = logo?.height ?? 32;
    return Number.isFinite(raw) && raw > 0 ? Math.min(MAX_HEIGHT_PX, Math.round(raw)) : 32;
});
const logoStyle = computed(() => ({
    height: `${clampedHeight.value}px`,
    width: 'auto',
}));
</script>

<!-- SVG logos are rendered strictly via <img>; never inlined or injected as raw HTML. -->
<template>
    <img
        v-if="logo && safeSrc"
        data-slot="brand-logo"
        :src="safeSrc"
        :alt="logo.alt"
        :height="clampedHeight"
        :style="logoStyle"
        decoding="async"
        :fetchpriority="aboveFold ? 'high' : 'low'"
        class="block max-w-full object-contain"
    />
</template>
