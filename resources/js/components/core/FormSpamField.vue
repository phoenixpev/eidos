<script lang="ts">
import { isSafeKey } from '../../engine/path';
import { DATA_SLOT } from '../../registry/constants';
import type { FormSpamConfig } from '../../types';

export const DEFAULT_CUSTOM_CAPTCHA_FIELD = '_spam_token' as const;

export const CAPTCHA_FIELD_NAMES = {
    turnstile: 'cf-turnstile-response',
    hcaptcha: 'h-captcha-response',
    recaptcha: 'g-recaptcha-response',
} as const satisfies Record<'turnstile' | 'hcaptcha' | 'recaptcha', string>;

export function getCaptchaFieldName(provider: string | null | undefined): string | null {
    if (typeof provider !== 'string') {
        return null;
    }
    const normalized = provider.trim();
    if (!normalized || !isSafeKey(normalized)) {
        return null;
    }
    if (Object.prototype.hasOwnProperty.call(CAPTCHA_FIELD_NAMES, normalized)) {
        return CAPTCHA_FIELD_NAMES[normalized as keyof typeof CAPTCHA_FIELD_NAMES];
    }
    return DEFAULT_CUSTOM_CAPTCHA_FIELD;
}
</script>

<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        spam: FormSpamConfig | null | undefined;
        honeypotValue?: string;
        captchaToken?: string;
    }>(),
    {
        honeypotValue: '',
        captchaToken: '',
    },
);

const emit = defineEmits<{
    'update:honeypotValue': [value: string];
    'update:captchaToken': [value: string];
}>();

const honeypot = computed(() => {
    const config = props.spam?.honeypot;
    if (!config) {
        return null;
    }
    const fieldName = typeof config.fieldName === 'string' ? config.fieldName.trim() : '';
    const tokenField = typeof config.tokenField === 'string' ? config.tokenField.trim() : '';
    if (
        !fieldName ||
        !tokenField ||
        !isSafeKey(fieldName) ||
        !isSafeKey(tokenField) ||
        fieldName === tokenField
    ) {
        return null;
    }
    return {
        ...config,
        fieldName,
        tokenField,
    };
});

const captcha = computed(() => {
    const config = props.spam?.captcha;
    if (!config || typeof config.provider !== 'string') {
        return null;
    }
    return config;
});

const captchaFieldName = computed<string | null>(() =>
    getCaptchaFieldName(captcha.value?.provider),
);

function handleHoneypotInput(event: Event): void {
    const target = event.target as HTMLInputElement | null;
    if (target) {
        emit('update:honeypotValue', target.value);
    }
}

function handleSetCaptchaToken(token: string): void {
    emit('update:captchaToken', token);
}
</script>

<template>
    <div
        v-if="honeypot"
        aria-hidden="true"
        :data-slot="DATA_SLOT.SPAM_HONEYPOT"
        style="position:absolute;inset-inline-start:-9999px;width:1px;height:1px;overflow:hidden;"
    >
        <input
            type="text"
            :name="honeypot.fieldName"
            :value="props.honeypotValue"
            tabindex="-1"
            autocomplete="new-password"
            data-1p-ignore
            data-lpignore="true"
            data-bwignore="true"
            data-form-type="other"
            aria-hidden="true"
            @input="handleHoneypotInput"
        />
        <input
            type="hidden"
            :name="honeypot.tokenField"
            :value="honeypot.token"
        />
    </div>

    <div
        v-if="captcha && captchaFieldName"
        :data-slot="DATA_SLOT.SPAM_CAPTCHA"
        :data-form-captcha-provider="captcha.provider"
        :data-form-captcha-sitekey="captcha.siteKey"
        :data-form-captcha-version="captcha.version ?? undefined"
        :data-form-captcha-action="captcha.action ?? undefined"
    >
        <input
            type="hidden"
            :name="captchaFieldName"
            :value="props.captchaToken"
        />
        <slot
            name="captcha"
            :provider="captcha.provider"
            :site-key="captcha.siteKey"
            :version="captcha.version ?? null"
            :action="captcha.action ?? null"
            :field-name="captchaFieldName"
            :token="props.captchaToken"
            :set-token="handleSetCaptchaToken"
        />
    </div>
</template>
