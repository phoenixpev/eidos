import { createFormBuilder } from '@eidos/laravel-forms';
import { resolveLucideIcon } from '@eidos/laravel-forms/icons/lucide';
import { pluginFieldComponents } from '@eidos/laravel-forms/plugins';
import { cropperPluginComponents } from '@eidos/laravel-forms/plugins/cropper';
import { createInertiaApp } from '@inertiajs/vue3';
import { createApp, h, type DefineComponent } from 'vue';
import StarRatingField from './components/StarRatingField.vue';
import { initDemoTheme } from './composables/useDemoTheme';

initDemoTheme();

const pages = import.meta.glob<{ default: DefineComponent }>('./Pages/**/*.vue');

createInertiaApp({
    title: (title) => (title ? `${title} - eidos/laravel-forms` : 'eidos/laravel-forms Demo'),
    resolve: async (name) => {
        const loader = pages[`./Pages/${name}.vue`];
        if (!loader) {
            throw new Error(`Inertia page not found: ./Pages/${name}.vue`);
        }
        const page = await loader();
        return page.default;
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(
                createFormBuilder({
                    iconResolver: resolveLucideIcon,
                    components: {
                        ...cropperPluginComponents,
                    },
                    fields: {
                        ...pluginFieldComponents,
                        'star-rating': StarRatingField,
                    },
                }),
            )
            .mount(el);
    },
    progress: {
        color: '#4f46e5',
    },
});
