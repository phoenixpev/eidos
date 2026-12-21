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
