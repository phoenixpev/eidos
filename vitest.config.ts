import { resolve } from 'node:path';
import vue from '@vitejs/plugin-vue';
import { defineConfig } from 'vitest/config';

export default defineConfig({
    plugins: [vue()],
    resolve: {
        alias: {
            '@': resolve(__dirname, 'resources/js'),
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
