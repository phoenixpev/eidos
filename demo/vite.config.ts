import path from 'node:path';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { defineConfig, searchForWorkspaceRoot } from 'vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        tailwindcss(),
    ],
    resolve: {
        alias: [
            {
                find: '@eidos/form-builder-core/embed-protocol',
                replacement: path.resolve(__dirname, '../packages/form-builder-core/src/embed-protocol/index.ts'),
            },
            {
                find: '@eidos/form-builder-core/browser',
                replacement: path.resolve(__dirname, '../packages/form-builder-core/src/browser/index.ts'),
            },
            {
                find: '@eidos/form-builder-core/testing',
                replacement: path.resolve(__dirname, '../packages/form-builder-core/src/testing/index.ts'),
            },
            {
                find: '@eidos/form-builder-core',
                replacement: path.resolve(__dirname, '../packages/form-builder-core/src/index.ts'),
            },
            {
                find: '@eidos/laravel-forms/testing/playwright',
                replacement: path.resolve(__dirname, '../resources/js/testing/playwright/index.ts'),
            },
            {
                find: '@eidos/laravel-forms/testing/vitest',
                replacement: path.resolve(__dirname, '../resources/js/testing/vitest/index.ts'),
            },
            {
                find: '@eidos/laravel-forms/testing',
                replacement: path.resolve(__dirname, '../resources/js/testing/index.ts'),
            },
            {
                find: '@eidos/laravel-forms/offline/sw',
                replacement: path.resolve(__dirname, '../resources/js/offline/sw.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/inputs',
                replacement: path.resolve(__dirname, '../resources/js/plugins/inputs.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/rich-text',
                replacement: path.resolve(__dirname, '../resources/js/plugins/rich-text.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/markdown',
                replacement: path.resolve(__dirname, '../resources/js/plugins/markdown.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/matrix',
                replacement: path.resolve(__dirname, '../resources/js/plugins/matrix.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/signature',
                replacement: path.resolve(__dirname, '../resources/js/plugins/signature.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/cropper',
                replacement: path.resolve(__dirname, '../resources/js/plugins/cropper.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/phone',
                replacement: path.resolve(__dirname, '../resources/js/plugins/phone.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/address',
                replacement: path.resolve(__dirname, '../resources/js/plugins/address.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/location',
                replacement: path.resolve(__dirname, '../resources/js/plugins/location.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/payment-stripe',
                replacement: path.resolve(__dirname, '../resources/js/plugins/payment-stripe.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/code-editor',
                replacement: path.resolve(__dirname, '../resources/js/plugins/code-editor.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/recurrence',
                replacement: path.resolve(__dirname, '../resources/js/plugins/recurrence.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/resumable',
                replacement: path.resolve(__dirname, '../resources/js/plugins/resumable.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/media-capture',
                replacement: path.resolve(__dirname, '../resources/js/plugins/media-capture.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins/annotator',
                replacement: path.resolve(__dirname, '../resources/js/plugins/annotator.ts'),
            },
            {
                find: '@eidos/laravel-forms/plugins',
                replacement: path.resolve(__dirname, '../resources/js/plugins/index.ts'),
            },
            {
                find: '@eidos/laravel-forms/admin',
                replacement: path.resolve(__dirname, '../resources/js/admin.ts'),
            },
            {
                find: '@eidos/laravel-forms/pages',
                replacement: path.resolve(__dirname, '../resources/js/pages.ts'),
            },
            {
                find: '@eidos/laravel-forms/embed',
                replacement: path.resolve(__dirname, '../resources/js/embed/customElement.ts'),
            },
            {
                find: '@eidos/laravel-forms/dev',
                replacement: path.resolve(__dirname, '../resources/js/dev.ts'),
            },
            {
                find: '@eidos/laravel-forms/icons/lucide',
                replacement: path.resolve(__dirname, '../resources/js/icons/lucide.ts'),
            },
            {
                find: '@eidos/laravel-forms/theme.css',
                replacement: path.resolve(__dirname, '../resources/css/theme.css'),
            },
            {
                find: '@eidos/laravel-forms',
                replacement: path.resolve(__dirname, '../resources/js/index.ts'),
            },
            {
                find: '@',
                replacement: path.resolve(__dirname, 'resources/js'),
            },
        ],
        dedupe: ['vue', '@inertiajs/vue3', 'reka-ui', '@lucide/vue', 'clsx', 'tailwind-merge'],
    },
    server: {
        fs: {
            allow: [searchForWorkspaceRoot(process.cwd()), path.resolve(__dirname, '..')],
        },
    },
});
