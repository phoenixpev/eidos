import { resolve } from 'node:path';
import vue from '@vitejs/plugin-vue';
import { defineConfig } from 'vitest/config';

export default defineConfig({
    plugins: [vue()],
    resolve: {
        alias: {
            '@eidos/form-builder-core/embed-protocol': resolve(__dirname, 'packages/form-builder-core/src/embed-protocol/index.ts'),
            '@eidos/form-builder-core/browser': resolve(__dirname, 'packages/form-builder-core/src/browser/index.ts'),
            '@eidos/form-builder-core/testing': resolve(__dirname, 'packages/form-builder-core/src/testing/index.ts'),
            '@eidos/form-builder-core': resolve(__dirname, 'packages/form-builder-core/src/index.ts'),
            '@eidos/laravel-forms/testing/playwright': resolve(__dirname, 'resources/js/testing/playwright/index.ts'),
            '@eidos/laravel-forms/testing/vitest': resolve(__dirname, 'resources/js/testing/vitest/index.ts'),
            '@eidos/laravel-forms/testing': resolve(__dirname, 'resources/js/testing/index.ts'),
            '@eidos/laravel-forms/offline/sw': resolve(__dirname, 'resources/js/offline/sw.ts'),
            '@eidos/laravel-forms/plugins/inputs': resolve(__dirname, 'resources/js/plugins/inputs.ts'),
            '@eidos/laravel-forms/plugins/rich-text': resolve(__dirname, 'resources/js/plugins/rich-text.ts'),
            '@eidos/laravel-forms/plugins/markdown': resolve(__dirname, 'resources/js/plugins/markdown.ts'),
            '@eidos/laravel-forms/plugins/matrix': resolve(__dirname, 'resources/js/plugins/matrix.ts'),
            '@eidos/laravel-forms/plugins/signature': resolve(__dirname, 'resources/js/plugins/signature.ts'),
            '@eidos/laravel-forms/plugins/cropper': resolve(__dirname, 'resources/js/plugins/cropper.ts'),
            '@eidos/laravel-forms/plugins/phone': resolve(__dirname, 'resources/js/plugins/phone.ts'),
            '@eidos/laravel-forms/plugins/address': resolve(__dirname, 'resources/js/plugins/address.ts'),
            '@eidos/laravel-forms/plugins/location': resolve(__dirname, 'resources/js/plugins/location.ts'),
            '@eidos/laravel-forms/plugins/payment-stripe': resolve(__dirname, 'resources/js/plugins/payment-stripe.ts'),
            '@eidos/laravel-forms/plugins/code-editor': resolve(__dirname, 'resources/js/plugins/code-editor.ts'),
            '@eidos/laravel-forms/plugins/recurrence': resolve(__dirname, 'resources/js/plugins/recurrence.ts'),
            '@eidos/laravel-forms/plugins/resumable': resolve(__dirname, 'resources/js/plugins/resumable.ts'),
            '@eidos/laravel-forms/plugins/media-capture': resolve(__dirname, 'resources/js/plugins/media-capture.ts'),
            '@eidos/laravel-forms/plugins/annotator': resolve(__dirname, 'resources/js/plugins/annotator.ts'),
            '@eidos/laravel-forms/plugins': resolve(__dirname, 'resources/js/plugins/index.ts'),
            '@eidos/laravel-forms/admin': resolve(__dirname, 'resources/js/admin.ts'),
            '@eidos/laravel-forms/pages': resolve(__dirname, 'resources/js/pages.ts'),
            '@eidos/laravel-forms/embed': resolve(__dirname, 'resources/js/embed/customElement.ts'),
            '@eidos/laravel-forms/dev': resolve(__dirname, 'resources/js/dev.ts'),
            '@eidos/laravel-forms/icons/lucide': resolve(__dirname, 'resources/js/icons/lucide.ts'),
            '@eidos/laravel-forms/theme.css': resolve(__dirname, 'resources/css/theme.css'),
            '@eidos/laravel-forms': resolve(__dirname, 'resources/js/index.ts'),
            '@': resolve(__dirname, 'resources/js'),
        },
    },
    test: {
        environment: 'happy-dom',
        setupFiles: ['./tests/Frontend/setup.ts'],
        include: ['tests/Frontend/**/*.spec.ts'],
        clearMocks: true,
    },
});
