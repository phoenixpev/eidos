import { resolve } from 'node:path';
import dts from 'unplugin-dts/vite';
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [
        dts({
            tsconfigPath: resolve(__dirname, 'tsconfig.dts.json'),
            include: ['src/**/*.ts'],
            entryRoot: resolve(__dirname, 'src'),
            outDirs: resolve(__dirname, 'dist'),
        }),
    ],
    build: {
        outDir: 'dist',
        emptyOutDir: true,
        sourcemap: true,
        lib: {
            entry: {
                index: resolve(__dirname, 'src/index.ts'),
                'browser/index': resolve(__dirname, 'src/browser/index.ts'),
                'testing/index': resolve(__dirname, 'src/testing/index.ts'),
                'embed-protocol/index': resolve(__dirname, 'src/embed-protocol/index.ts'),
            },
            formats: ['es', 'cjs'],
            fileName: (format, entryName) => `${entryName}.${format === 'es' ? 'js' : 'cjs'}`,
        },
    },
});
