import { resolve } from 'node:path';
import vue from '@vitejs/plugin-vue';
import { defineConfig } from 'vitest/config';

export default defineConfig({
    plugins: [vue()],
    resolve: {
        alias: {
            '@': resolve(__dirname, 'resources/js'),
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
            '@eidos/laravel-forms': resolve(__dirname, 'resources/js/index.ts'),
        },
    },
    test: {
        environment: 'happy-dom',
        setupFiles: ['./tests/Frontend/setup.ts'],
        include: ['tests/Frontend/**/*.spec.ts'],
        clearMocks: true,
    },
});
