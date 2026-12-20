<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '../../../engine/cn';
import type { OptionItem, OptionTemplate } from '../../../types';

interface BadgeMeta {
    label: string;
    variant?: 'default' | 'success' | 'warning' | 'danger' | 'primary';
}

const props = withDefaults(
    defineProps<{
        option: OptionItem;
        template?: OptionTemplate;
        selected?: boolean;
        compact?: boolean;
    }>(),
    {
        template: 'simple',
        selected: false,
        compact: false,
    },
);

const SAFE_IMAGE_URL_RE = /^(?:https?:\/\/|\/(?![/\\])|data:image\/(?:png|jpeg|webp|gif);base64,)/i;

const BADGE_VARIANT_CLASSES: Record<string, string> = {
    default: 'bg-fb-surface-muted text-fb-muted border-fb-border',
    primary: 'bg-fb-primary/10 text-fb-primary border-fb-primary/25',
    success: 'bg-fb-success/10 text-fb-success border-fb-success/25',
    warning: 'bg-fb-warning/15 text-fb-foreground border-fb-warning/35',
    danger: 'bg-fb-danger/10 text-fb-danger border-fb-danger/25',
};

const avatarUrl = computed<string | null>(() => {
    const meta = props.option.meta;
    if (!meta) {
        return null;
    }
    const candidate =
        typeof meta.avatar === 'string'
            ? meta.avatar
            : typeof meta.avatarUrl === 'string'
              ? meta.avatarUrl
              : typeof meta.avatar_url === 'string'
                ? meta.avatar_url
                : null;
    const trimmed = candidate?.trim();
    if (!trimmed || trimmed.includes('\\') || !SAFE_IMAGE_URL_RE.test(trimmed)) {
        return null;
    }
    return trimmed;
});

const initials = computed(() => {
    const parts = props.option.label
        .trim()
        .split(/\s+/)
        .filter((part) => part.length > 0);
    if (parts.length === 0) {
        return '?';
    }
    const first = parts[0]?.[0] ?? '';
    const second = parts.length > 1 ? (parts[parts.length - 1]?.[0] ?? '') : '';
    return (first + second).toUpperCase();
});

const subtitle = computed<string | null>(() => {
    if (props.option.description) {
        return props.option.description;
    }
    const metaSubtitle = props.option.meta?.subtitle;
    return typeof metaSubtitle === 'string' && metaSubtitle.length > 0 ? metaSubtitle : null;
});

const badges = computed<BadgeMeta[]>(() => {
    const meta = props.option.meta;
    if (!meta) {
        return [];
    }
    if (typeof meta.badge === 'string' && meta.badge.trim().length > 0) {
        const variant =
            typeof meta.badgeVariant === 'string' ? meta.badgeVariant : 'default';
        return [
            {
                label: meta.badge,
                variant:
                    variant === 'primary' ||
                    variant === 'success' ||
                    variant === 'warning' ||
                    variant === 'danger'
                        ? variant
                        : 'default',
            },
        ];
    }
    if (!Array.isArray(meta.badges)) {
        return [];
    }
    const out: BadgeMeta[] = [];
    for (const raw of meta.badges) {
        if (typeof raw === 'string' && raw.trim().length > 0) {
            out.push({ label: raw, variant: 'default' });
        } else if (typeof raw === 'object' && raw !== null) {
            const rec = raw as Record<string, unknown>;
            if (typeof rec.label === 'string' && rec.label.trim().length > 0) {
                const v = rec.variant;
                out.push({
                    label: rec.label,
                    variant:
                        v === 'primary' || v === 'success' || v === 'warning' || v === 'danger'
                            ? v
                            : 'default',
                });
            }
        }
    }
    return out;
});

function badgeClasses(variant: string | undefined): string {
    return BADGE_VARIANT_CLASSES[variant ?? 'default'] ?? BADGE_VARIANT_CLASSES.default ?? '';
}
</script>

<template>
    <span
        v-if="template === 'avatar_with_subtitle'"
        class="flex min-w-0 items-center gap-2.5 text-start"
    >
        <img
            v-if="avatarUrl"
            :src="avatarUrl"
            :alt="''"
            class="bg-fb-surface-muted size-7 shrink-0 rounded-full object-cover"
            loading="lazy"
            referrerpolicy="no-referrer"
        />
        <span
            v-else
            aria-hidden="true"
            class="bg-fb-primary/10 text-fb-primary flex size-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold"
        >
            {{ initials }}
        </span>
        <span class="flex min-w-0 flex-col">
            <span :class="cn('truncate text-sm', selected && 'font-medium')">
                {{ option.label }}
            </span>
            <span v-if="!compact && subtitle" class="text-fb-muted truncate text-xs">
                {{ subtitle }}
            </span>
        </span>
    </span>

    <span
        v-else-if="template === 'with_description'"
        class="flex min-w-0 flex-col gap-0.5 text-start"
    >
        <span :class="cn('truncate text-sm', selected && 'font-medium')">
            {{ option.label }}
        </span>
        <span v-if="!compact && subtitle" class="text-fb-muted line-clamp-2 text-xs">
            {{ subtitle }}
        </span>
    </span>

    <span
        v-else-if="template === 'badge_row'"
        class="flex min-w-0 flex-col gap-1 text-start"
    >
        <span class="flex min-w-0 flex-wrap items-center gap-1.5">
            <span :class="cn('truncate text-sm', selected && 'font-medium')">
                {{ option.label }}
            </span>
            <span
                v-for="(badge, idx) in badges"
                :key="`${badge.label}-${idx}`"
                :class="
                    cn(
                        'inline-flex shrink-0 items-center rounded-full border px-2 py-0.5 text-[11px] leading-none font-medium',
                        badgeClasses(badge.variant),
                    )
                "
            >
                {{ badge.label }}
            </span>
        </span>
        <span v-if="!compact && subtitle" class="text-fb-muted truncate text-xs">
            {{ subtitle }}
        </span>
    </span>

    <span v-else :class="cn('truncate text-sm', selected && 'font-medium')">
        {{ option.label }}
    </span>
</template>
