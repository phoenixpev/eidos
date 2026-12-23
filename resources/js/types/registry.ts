import type { Component } from 'vue';
import type { MapAdapter } from './fields-additional';
import type { AutosaveDriver } from './runtime';
import type { Density, ErrorDisplayConfig, LabelPosition, ThemePreset } from './schema';

export type IconResolver = (name: string) => Component | null;

export interface ThemeConfig {
    preset: ThemePreset;
    density: Density;
    labelPosition: LabelPosition;
    errorDisplay: ErrorDisplayConfig;
    baseHeadingLevel: number;
}

export interface FormBuilderRegistry {
    components: Map<string, Component>;
    fields: Map<string, Component>;
    display: Map<string, Component>;
    layouts: Map<string, Component>;
    actions: Map<string, Component>;
    autosaveDrivers: Map<string, AutosaveDriver>;
    mapAdapters: Map<string, MapAdapter>;
    iconResolver: IconResolver;
    theme: ThemeConfig;
    registerComponent: (name: string, component: Component) => void;
    registerField: (name: string, component: Component) => void;
    registerDisplay: (name: string, component: Component) => void;
    registerLayout: (name: string, component: Component) => void;
    registerAction: (name: string, component: Component) => void;
    registerAutosaveDriver: (name: string, driver: AutosaveDriver) => void;
    registerMapAdapter: (name: string, adapter: MapAdapter) => void;
    resolveComponent: (name: string) => Component | null;
    resolveField: (name: string) => Component | null;
    resolveDisplay: (name: string) => Component | null;
    resolveLayout: (name: string) => Component | null;
    resolveAction: (name: string) => Component | null;
    resolveAutosaveDriver: (name: string) => AutosaveDriver | null;
    resolveMapAdapter: (name: string) => MapAdapter | null;
    resolveIcon: (name: string | null | undefined) => Component | null;
}

export interface FormBuilderPluginOptions {
    components?: Record<string, Component>;
    fields?: Record<string, Component>;
    display?: Record<string, Component>;
    layouts?: Record<string, Component>;
    actions?: Record<string, Component>;
    autosaveDrivers?: Record<string, AutosaveDriver>;
    mapAdapters?: Record<string, MapAdapter>;
    iconResolver?: IconResolver;
    theme?: Partial<ThemeConfig>;
}

export type CreateRegistryOptions = FormBuilderPluginOptions;

export interface FormBuilderPluginContext {
    registry: FormBuilderRegistry;
}
