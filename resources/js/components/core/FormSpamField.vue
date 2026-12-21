<script lang="ts">
import type { FormSpamConfig } from '../../types';

export const CAPTCHA_FIELD_NAMES = {
    turnstile: 'cf-turnstile-response',
    hcaptcha: 'h-captcha-response',
    recaptcha: 'g-recaptcha-response',
} as const satisfies Record<NonNullable<FormSpamConfig['captcha']>['provider'], string>;

export function getCaptchaFieldName(provider: string | null | undefined): string | null {
    if (!provider) {
        return null;
    }
    if (Object.prototype.hasOwnProperty.call(CAPTCHA_FIELD_NAMES, provider)) {
        return CAPTCHA_FIELD_NAMES[provider as keyof typeof CAPTCHA_FIELD_NAMES];
    }
    return null;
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
    if (!config || !config.fieldName || !config.tokenField) {
        return null;
    }
    return config;
});

const captcha = computed(() => {
    const config = props.spam?.captcha;
    if (!config || !config.provider) {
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
        data-slot="spam-honeypot"
        style="position:absolute;inset-inline-start:-9999px;width:1px;height:1px;overflow:hidden;"
    >
        <input
            type="text"
            :name="honeypot.fieldName"
            :value="props.honeypotValue"
            tabindex="-1"
            autocomplete="new-password"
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
        data-slot="spam-captcha"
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
