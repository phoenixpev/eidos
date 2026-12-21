import { resolve } from 'node:path';
import vue from '@vitejs/plugin-vue';
import dts from 'unplugin-dts/vite';
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [
        vue(),
        dts({
            tsconfigPath: resolve(__dirname, 'tsconfig.json'),
            include: ['resources/js/**/*.ts', 'resources/js/**/*.vue'],
            entryRoot: resolve(__dirname, 'resources/js'),
            outDirs: resolve(__dirname, 'dist'),
            cleanVueFileName: true,
        }),
    ],
    resolve: {
        alias: {
            '@': resolve(__dirname, 'resources/js'),
        },
    },
    build: {
        outDir: 'dist',
        emptyOutDir: true,
        sourcemap: true,
        lib: {
            entry: {
                index: resolve(__dirname, 'resources/js/index.ts'),
                dev: resolve(__dirname, 'resources/js/dev.ts'),
                'icons/lucide': resolve(__dirname, 'resources/js/icons/lucide.ts'),
                'plugins/index': resolve(__dirname, 'resources/js/plugins/index.ts'),
                'plugins/inputs': resolve(__dirname, 'resources/js/plugins/inputs.ts'),
                'plugins/rich-text': resolve(__dirname, 'resources/js/plugins/rich-text.ts'),
                'plugins/markdown': resolve(__dirname, 'resources/js/plugins/markdown.ts'),
                'plugins/matrix': resolve(__dirname, 'resources/js/plugins/matrix.ts'),
                'plugins/signature': resolve(__dirname, 'resources/js/plugins/signature.ts'),
                'plugins/cropper': resolve(__dirname, 'resources/js/plugins/cropper.ts'),
            },
            formats: ['es', 'cjs'],
            fileName: (format, entryName) => `${entryName}.${format === 'es' ? 'js' : 'cjs'}`,
        },
        rollupOptions: {
            external: (id) =>
                [
                    'vue',
                    '@inertiajs/vue3',
                    'reka-ui',
                    '@lucide/vue',
                    '@tanstack/vue-virtual',
                    'tailwindcss',
                    'clsx',
                    'tailwind-merge',
                ].some((pkg) => id === pkg || id.startsWith(`${pkg}/`)),
        },
    },
});
