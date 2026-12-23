import { defineCustomElement, type App } from 'vue';
import FormEmbedRoot from './FormEmbedRoot.vue';

export const DEFAULT_EMBED_TAG = 'vendor-form' as const;

export interface FormEmbedElementOptions {
    shadowRoot?: boolean;
    nonce?: string;
    styles?: string[];
    configureApp?: (app: App) => void;
}

/**
 * Builds the Vue 3.5 custom element constructor with Shadow DOM portal support
 * (Reka UI ConfigProvider teleports into the shadow root's `[data-slot="embed-portal"]`).
 */
export function defineFormEmbedElement(
    options: FormEmbedElementOptions = {},
): CustomElementConstructor {
    return defineCustomElement(FormEmbedRoot, {
        shadowRoot: options.shadowRoot ?? true,
        nonce: options.nonce,
        styles: options.styles ?? [],
        configureApp: options.configureApp,
    });
}

export function registerFormEmbedElement(
    tagName: string = DEFAULT_EMBED_TAG,
    options: FormEmbedElementOptions = {},
): CustomElementConstructor | null {
    if (typeof customElements === 'undefined') {
        return null;
    }
    const existing = customElements.get(tagName);
    if (existing) {
        return existing;
    }
    const ctor = defineFormEmbedElement(options);
    customElements.define(tagName, ctor);
    return ctor;
}
