import type { App, Plugin } from 'vue';
import { FORM_BUILDER_PLUGIN_KEY } from './composables/context';
import { createRegistry } from './registry/createRegistry';
import type { FormBuilderPluginContext, FormBuilderPluginOptions } from './types';

export function createFormBuilderContext(
    options: FormBuilderPluginOptions = {},
): FormBuilderPluginContext {
    return {
        registry: createRegistry(options),
    };
}

export function createFormBuilder(options: FormBuilderPluginOptions = {}): Plugin {
    const context = createFormBuilderContext(options);

    return {
        install(app: App): void {
            app.provide(FORM_BUILDER_PLUGIN_KEY, context);
        },
    };
}

export { FORM_BUILDER_PLUGIN_KEY };
