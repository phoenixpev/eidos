import type { Component } from 'vue';
import {
    indexedDbAutosaveDriver,
    localStorageAutosaveDriver,
    nullAutosaveDriver,
    serverAutosaveDriver,
    sessionStorageAutosaveDriver,
} from '../drivers';
import type {
    AutosaveDriver,
    FormBuilderPluginOptions,
    FormBuilderRegistry,
    IconResolver,
    MapAdapter,
    ThemeConfig,
} from '../types';
import { DEFAULT_BASE_HEADING_LEVEL } from './constants';
import {
    defaultActionComponents,
    defaultDisplayComponents,
    defaultFieldComponents,
    defaultLayoutComponents,
} from './defaults';

const DEFAULT_THEME_CONFIG: ThemeConfig = {
    preset: 'default',
    density: 'comfortable',
    labelPosition: 'top',
    errorDisplay: {
        strategy: 'first',
        placement: 'inline',
    },
    baseHeadingLevel: DEFAULT_BASE_HEADING_LEVEL,
};

const defaultIconResolver: IconResolver = () => null;

function registerMap<T>(target: Map<string, T>, entries?: Record<string, T>): void {
    if (!entries) {
        return;
    }
    for (const [key, value] of Object.entries(entries)) {
        target.set(key, value);
    }
}

export function createRegistry(options: FormBuilderPluginOptions = {}): FormBuilderRegistry {
    const components = new Map<string, Component>();
    const fields = new Map<string, Component>();
    const display = new Map<string, Component>();
    const layouts = new Map<string, Component>();
    const actions = new Map<string, Component>();
    const autosaveDrivers = new Map<string, AutosaveDriver>([
        ['local_storage', localStorageAutosaveDriver],
        ['session_storage', sessionStorageAutosaveDriver],
        ['indexed_db', indexedDbAutosaveDriver],
        ['database', serverAutosaveDriver],
        ['cache', serverAutosaveDriver],
        ['null', nullAutosaveDriver],
    ]);
    const mapAdapters = new Map<string, MapAdapter>();

    registerMap(fields, defaultFieldComponents);
    registerMap(display, defaultDisplayComponents);
    registerMap(layouts, defaultLayoutComponents);
    registerMap(actions, defaultActionComponents);

    registerMap(components, options.components);
    registerMap(fields, options.fields);
    registerMap(display, options.display);
    registerMap(layouts, options.layouts);
    registerMap(actions, options.actions);
    registerMap(autosaveDrivers, options.autosaveDrivers);
    registerMap(mapAdapters, options.mapAdapters);

    const iconResolver: IconResolver = options.iconResolver ?? defaultIconResolver;

    const theme: ThemeConfig = {
        preset: options.theme?.preset ?? DEFAULT_THEME_CONFIG.preset,
        density: options.theme?.density ?? DEFAULT_THEME_CONFIG.density,
        labelPosition: options.theme?.labelPosition ?? DEFAULT_THEME_CONFIG.labelPosition,
        errorDisplay: options.theme?.errorDisplay
            ? { ...options.theme.errorDisplay }
            : { ...DEFAULT_THEME_CONFIG.errorDisplay },
        baseHeadingLevel: options.theme?.baseHeadingLevel ?? DEFAULT_THEME_CONFIG.baseHeadingLevel,
    };

    const registry: FormBuilderRegistry = {
        components,
        fields,
        display,
        layouts,
        actions,
        autosaveDrivers,
        mapAdapters,
        iconResolver,
        theme,

        registerComponent(name, component) {
            components.set(name, component);
        },

        registerField(name, component) {
            fields.set(name, component);
        },

        registerDisplay(name, component) {
            display.set(name, component);
        },

        registerLayout(name, component) {
            layouts.set(name, component);
        },

        registerAction(name, component) {
            actions.set(name, component);
        },

        registerAutosaveDriver(name, driver) {
            autosaveDrivers.set(name, driver);
        },

        registerMapAdapter(name, adapter) {
            mapAdapters.set(name, adapter);
        },

        resolveComponent(name) {
            return components.get(name) ?? null;
        },

        resolveField(name) {
            return fields.get(name) ?? null;
        },

        resolveDisplay(name) {
            return display.get(name) ?? null;
        },

        resolveLayout(name) {
            return layouts.get(name) ?? null;
        },

        resolveAction(name) {
            return actions.get(name) ?? null;
        },

        resolveAutosaveDriver(name) {
            return autosaveDrivers.get(name) ?? null;
        },

        resolveMapAdapter(name) {
            return mapAdapters.get(name) ?? null;
        },

        resolveIcon(name) {
            if (!name) {
                return null;
            }
            return registry.iconResolver(name);
        },
    };

    return registry;
}
