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
