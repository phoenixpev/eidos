import { cpSync, existsSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, relative, resolve } from 'node:path';
import vue from '@vitejs/plugin-vue';
import dts from 'unplugin-dts/vite';
import { defineConfig } from 'vite';

const coreDistDir = resolve(__dirname, 'packages/form-builder-core/dist');
const outDir = resolve(__dirname, 'dist');
const bundledCoreDtsDir = resolve(outDir, '_core');

function rewriteCoreDtsImports(dir: string): void {
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const fullPath = resolve(dir, entry.name);
        if (entry.isDirectory()) {
            if (fullPath === bundledCoreDtsDir) {
                continue;
            }
            rewriteCoreDtsImports(fullPath);
            continue;
        }
        if (!entry.isFile() || !entry.name.endsWith('.d.ts')) {
            continue;
        }
        const content = readFileSync(fullPath, 'utf8');
        if (!content.includes('packages/form-builder-core/src/')) {
            continue;
        }
        const updated = content.replace(
            /(['"])(?:\.\.\/)+packages\/form-builder-core\/src\/([^'"]+?)(?:\.ts)?\1/g,
            (_match, quote: string, subPath: string) => {
                const targetFile = resolve(bundledCoreDtsDir, subPath);
                let rel = relative(dirname(fullPath), targetFile).replace(/\\/g, '/');
                if (!rel.startsWith('.')) {
                    rel = `./${rel}`;
                }
                return `${quote}${rel}${quote}`;
            },
        );
        if (updated !== content) {
            writeFileSync(fullPath, updated, 'utf8');
        }
    }
}

export default defineConfig({
    plugins: [
        vue(),
        dts({
            tsconfigPath: resolve(__dirname, 'tsconfig.json'),
            include: ['resources/js/**/*.ts', 'resources/js/**/*.vue'],
            entryRoot: resolve(__dirname, 'resources/js'),
            outDirs: outDir,
            cleanVueFileName: true,
            afterBuild: () => {
                if (!existsSync(coreDistDir)) {
                    throw new Error(
                        `Missing ${coreDistDir}; build @eidos/form-builder-core before @eidos/laravel-forms.`,
                    );
                }
                cpSync(coreDistDir, bundledCoreDtsDir, {
                    recursive: true,
                    filter: (src) => !src.endsWith('.js') && !src.endsWith('.cjs') && !src.endsWith('.map'),
                });
                rewriteCoreDtsImports(outDir);
            },
        }),
    ],
    resolve: {
        alias: [
            {
                find: '@eidos/form-builder-core/embed-protocol',
                replacement: resolve(__dirname, 'packages/form-builder-core/src/embed-protocol/index.ts'),
            },
            {
                find: '@eidos/form-builder-core/browser',
                replacement: resolve(__dirname, 'packages/form-builder-core/src/browser/index.ts'),
            },
            {
                find: '@eidos/form-builder-core/testing',
                replacement: resolve(__dirname, 'packages/form-builder-core/src/testing/index.ts'),
            },
            {
                find: '@eidos/form-builder-core',
                replacement: resolve(__dirname, 'packages/form-builder-core/src/index.ts'),
            },
            {
                find: '@',
                replacement: resolve(__dirname, 'resources/js'),
            },
        ],
    },
    build: {
        outDir: 'dist',
        emptyOutDir: true,
        sourcemap: true,
        lib: {
            entry: {
                index: resolve(__dirname, 'resources/js/index.ts'),
                dev: resolve(__dirname, 'resources/js/dev.ts'),
                admin: resolve(__dirname, 'resources/js/admin.ts'),
                pages: resolve(__dirname, 'resources/js/pages.ts'),
                'offline/sw': resolve(__dirname, 'resources/js/offline/sw.ts'),
                embed: resolve(__dirname, 'resources/js/embed/customElement.ts'),
                'embed/loader': resolve(__dirname, 'resources/js/embed/loader.ts'),
                'testing/index': resolve(__dirname, 'resources/js/testing/index.ts'),
                'testing/playwright/index': resolve(__dirname, 'resources/js/testing/playwright/index.ts'),
                'testing/vitest/index': resolve(__dirname, 'resources/js/testing/vitest/index.ts'),
                'icons/lucide': resolve(__dirname, 'resources/js/icons/lucide.ts'),
                'plugins/index': resolve(__dirname, 'resources/js/plugins/index.ts'),
                'plugins/inputs': resolve(__dirname, 'resources/js/plugins/inputs.ts'),
                'plugins/rich-text': resolve(__dirname, 'resources/js/plugins/rich-text.ts'),
                'plugins/markdown': resolve(__dirname, 'resources/js/plugins/markdown.ts'),
                'plugins/matrix': resolve(__dirname, 'resources/js/plugins/matrix.ts'),
                'plugins/signature': resolve(__dirname, 'resources/js/plugins/signature.ts'),
                'plugins/cropper': resolve(__dirname, 'resources/js/plugins/cropper.ts'),
                'plugins/phone': resolve(__dirname, 'resources/js/plugins/phone.ts'),
                'plugins/address': resolve(__dirname, 'resources/js/plugins/address.ts'),
                'plugins/location': resolve(__dirname, 'resources/js/plugins/location.ts'),
                'plugins/payment-stripe': resolve(__dirname, 'resources/js/plugins/payment-stripe.ts'),
                'plugins/code-editor': resolve(__dirname, 'resources/js/plugins/code-editor.ts'),
                'plugins/recurrence': resolve(__dirname, 'resources/js/plugins/recurrence.ts'),
                'plugins/resumable': resolve(__dirname, 'resources/js/plugins/resumable.ts'),
                'plugins/media-capture': resolve(__dirname, 'resources/js/plugins/media-capture.ts'),
                'plugins/annotator': resolve(__dirname, 'resources/js/plugins/annotator.ts'),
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
                    'libphonenumber-js',
                    'leaflet',
                    'maplibre-gl',
                    '@stripe/stripe-js',
                    '@playwright/test',
                    '@axe-core/playwright',
                    'vitest',
                    '@vue/test-utils',
                    'codemirror',
                    '@codemirror/state',
                    '@codemirror/view',
                    '@codemirror/commands',
                    '@codemirror/language',
                    '@codemirror/lint',
                    '@codemirror/lang-',
                ].some((pkg) =>
                    pkg.endsWith('-')
                        ? id.startsWith(pkg)
                        : id === pkg || id.startsWith(`${pkg}/`),
                ),
        },
    },
});
