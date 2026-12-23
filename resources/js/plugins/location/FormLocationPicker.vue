<script lang="ts">
import type { LocationValue, MapAdapter } from '../../types/fields-additional';
import type { FieldComponentProps } from '../../types/schema';

export interface LocationPickerComponentProps extends FieldComponentProps<LocationValue | null> {
    mapAdapter?: MapAdapter;
    fetchImpl?: typeof fetch;
}
</script>

<script setup lang="ts">
import {
    computed,
    nextTick,
    onBeforeUnmount,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue';
import FormClientOnly from '../../components/core/FormClientOnly.vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { useFormBuilderRegistry, useOptionalFormRuntime } from '../../composables/context';
import type {
    LocationConfig,
    MapAdapterInstance,
} from '../../types/fields-additional';
import type { FieldSchema } from '../../types/schema';
import { decodeBasicEntities, resolveMapAdapterFromRegistry } from './mapAdapters';
import { useLocationPicker } from './useLocationPicker';

const props = defineProps<LocationPickerComponentProps>();

const emit = defineEmits<{
    'update:modelValue': [value: LocationValue | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const registry = useFormBuilderRegistry();

function readLocationConfig(field: FieldSchema): LocationConfig {
    const raw =
        (field.props.location as Partial<LocationConfig> | undefined) ??
        (field as FieldSchema & { location?: Partial<LocationConfig> }).location;
    const center: [number, number] =
        Array.isArray(raw?.center) && raw.center.length === 2
            ? [Number(raw.center[0]), Number(raw.center[1])]
            : [51.5074, -0.1278];
    return {
        center,
        zoom: typeof raw?.zoom === 'number' ? raw.zoom : 13,
        minZoom: typeof raw?.minZoom === 'number' ? raw.minZoom : 2,
        maxZoom: typeof raw?.maxZoom === 'number' ? raw.maxZoom : 19,
        bounds: raw?.bounds ?? null,
        precision: typeof raw?.precision === 'number' ? raw.precision : 6,
        allowGeolocation: raw?.allowGeolocation !== false,
        searchable: raw?.searchable === true,
        reverseGeocode: raw?.reverseGeocode === true,
        tiles: raw?.tiles ?? {
            type: 'raster',
            url: '',
            attribution: '© OpenStreetMap contributors',
            maxZoom: 19,
        },
        geocodeEndpoint: typeof raw?.geocodeEndpoint === 'string' ? raw.geocodeEndpoint : null,
        reverseEndpoint: typeof raw?.reverseEndpoint === 'string' ? raw.reverseEndpoint : null,
        height: typeof raw?.height === 'string' && raw.height.length > 0 ? raw.height : '20rem',
        adapter: typeof raw?.adapter === 'string' ? raw.adapter : 'leaflet',
    };
}

const config = computed<LocationConfig>(() => readLocationConfig(props.field));
const isViewMode = computed(() => runtime?.schema.value.mode === 'view');
const isControlDisabled = computed(() => props.disabled || props.readonly);
const resolvedLabel = computed(() => props.field.label || 'Location');
const plainAttribution = computed(() => decodeBasicEntities(config.value.tiles.attribution));

const mapContainerRef = useTemplateRef<HTMLElement>('mapContainerEl');
const adapterInstance = shallowRef<MapAdapterInstance | null>(null);
const tileError = shallowRef(false);
const adapterError = shallowRef<string | null>(null);
const coordsOpen = shallowRef(false);
const searchText = shallowRef('');
const latDraft = shallowRef('');
const lngDraft = shallowRef('');

let cleanupMoveEnd: (() => void) | null = null;
let cleanupDragEnd: (() => void) | null = null;
let mountSeq = 0;

const picker = useLocationPicker({
    fieldPath: props.field.path,
    precision: () => config.value.precision,
    bounds: () => config.value.bounds,
    reverseGeocode: () => config.value.reverseGeocode,
    geocodeEndpoint: () => config.value.geocodeEndpoint,
    reverseEndpoint: () => config.value.reverseEndpoint,
    defaultCenter: () => config.value.center,
    modelValue: () => props.modelValue,
    fetchImpl: props.fetchImpl,
    onUpdateModelValue: (next) => {
        emit('update:modelValue', next);
    },
    onCenterRequested: (coords) => {
        adapterInstance.value?.setView(coords);
        adapterInstance.value?.setMarker(coords);
    },
});

watch(
    () => [picker.latInput.value, picker.lngInput.value] as const,
    ([lat, lng]) => {
        latDraft.value = lat;
        lngDraft.value = lng;
    },
    { immediate: true },
);

function onContainerTileError(): void {
    tileError.value = true;
}

function onContainerTileLoad(): void {
    tileError.value = false;
}

function destroyAdapter(): void {
    if (cleanupMoveEnd) {
        cleanupMoveEnd();
        cleanupMoveEnd = null;
    }
    if (cleanupDragEnd) {
        cleanupDragEnd();
        cleanupDragEnd = null;
    }
    if (adapterInstance.value) {
        adapterInstance.value.destroy();
        adapterInstance.value = null;
    }
}

async function mountAdapter(el: HTMLElement): Promise<void> {
    destroyAdapter();
    const seq = ++mountSeq;
    adapterError.value = null;
    tileError.value = false;

    const adapter =
        props.mapAdapter ??
        resolveMapAdapterFromRegistry(registry, config.value.adapter ?? 'leaflet');
    if (!adapter) {
        adapterError.value = 'Interactive map is unavailable. Use search or coordinates below.';
        return;
    }

    try {
        const instance = await adapter.mount(el, config.value, picker.value.value);
        if (seq !== mountSeq || el !== mapContainerRef.value) {
            instance.destroy();
            return;
        }
        adapterInstance.value = instance;
        if (instance.onMarkerDragEnd) {
            cleanupDragEnd = instance.onMarkerDragEnd((coords) => {
                if (!isControlDisabled.value) {
                    picker.setCoordinatesFromDrag(coords[0], coords[1]);
                }
            });
        }
        if (instance.onMoveEnd) {
            cleanupMoveEnd = instance.onMoveEnd(() => {
                // Center crosshair tracks map viewport on button activation.
            });
        }
    } catch {
        if (seq === mountSeq) {
            adapterError.value = 'Map library is not installed. Use search or coordinates below.';
        }
    }
}

watch(
    mapContainerRef,
    (el, prevEl) => {
        if (prevEl) {
            prevEl.removeEventListener('fb-tile-error', onContainerTileError);
            prevEl.removeEventListener('fb-tile-load', onContainerTileLoad);
        }
        if (el && !isViewMode.value) {
            el.addEventListener('fb-tile-error', onContainerTileError);
            el.addEventListener('fb-tile-load', onContainerTileLoad);
            void nextTick(() => {
                if (mapContainerRef.value === el) {
                    void mountAdapter(el);
                }
            });
        } else {
            destroyAdapter();
        }
    },
    { flush: 'post' },
);

watch(
    () => picker.value.value,
    (loc) => {
        adapterInstance.value?.setMarker(loc ? [loc.lat, loc.lng] : null);
    },
);

onBeforeUnmount(() => {
    mountSeq += 1;
    if (mapContainerRef.value) {
        mapContainerRef.value.removeEventListener('fb-tile-error', onContainerTileError);
        mapContainerRef.value.removeEventListener('fb-tile-load', onContainerTileLoad);
    }
    destroyAdapter();
});

function handleSetFromCenter(): void {
    if (isControlDisabled.value) {
        return;
    }
    const center = adapterInstance.value?.getCenter() ?? config.value.center;
    picker.setFromMapCenter(center);
}

function handleSearchSubmit(): void {
    if (isControlDisabled.value) {
        return;
    }
    void picker.search(searchText.value);
}

function handleApplyCoordinates(): void {
    if (isControlDisabled.value) {
        return;
    }
    picker.applyCoordinateInputs(latDraft.value, lngDraft.value);
}

const latInputId = computed(() => `${props.id}-lat`);
const lngInputId = computed(() => `${props.id}-lng`);
const searchInputId = computed(() => `${props.id}-search`);
const coordsPanelId = computed(() => `${props.id}-coords`);
const viewText = computed<string>(() => {
    const loc = picker.value.value;
    if (!loc) {
        return props.field.emptyDisplay ?? '—';
    }
    const coords = `${loc.lat.toFixed(config.value.precision)}, ${loc.lng.toFixed(config.value.precision)}`;
    return loc.label ? `${loc.label} (${coords})` : coords;
});
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading"
        :use-fieldset="true"
    >
        <template #default="{ describedBy }">
            <div v-if="isViewMode" data-slot="location-view" class="text-fb-foreground text-sm tabular-nums">
                {{ viewText }}
            </div>

            <div v-else class="w-full space-y-2.5" :aria-describedby="describedBy" data-slot="location-picker">
                <!-- Forward geocode search (explicit submit only; never nested <form>) -->
                <div v-if="config.searchable && config.geocodeEndpoint" role="search" :aria-label="`Search ${resolvedLabel}`" class="space-y-1.5">
                    <div class="flex items-stretch gap-2">
                        <label :for="searchInputId" class="sr-only">Search location</label>
                        <input
                            :id="searchInputId"
                            v-model="searchText"
                            type="search"
                            placeholder="Search place or address…"
                            :disabled="isControlDisabled"
                            data-slot="location-search-input"
                            class="border-fb-border bg-fb-surface text-fb-foreground placeholder:text-fb-muted focus-visible:ring-fb-ring min-w-0 flex-1 rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-sm disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                            @keydown.enter.prevent="handleSearchSubmit"
                        />
                        <button
                            type="button"
                            :disabled="isControlDisabled || picker.searching.value"
                            data-slot="location-search-submit"
                            class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring shrink-0 rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-sm font-medium disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                            @click="handleSearchSubmit"
                        >
                            {{ picker.searching.value ? 'Searching…' : 'Search' }}
                        </button>
                    </div>

                    <p
                        v-if="picker.searchError.value"
                        role="alert"
                        class="text-fb-danger text-xs"
                    >
                        {{ picker.searchError.value }}
                    </p>

                    <ul
                        v-if="picker.results.value.length > 0"
                        class="border-fb-border-subtle bg-fb-surface divide-fb-border-subtle divide-y overflow-hidden rounded-[var(--radius-fb-input)] border"
                    >
                        <li v-for="(item, idx) in picker.results.value" :key="`${item.lat}-${item.lng}-${idx}`">
                            <button
                                type="button"
                                data-slot="location-search-result"
                                class="fb-touch-target hover:bg-fb-surface-muted focus-visible:ring-fb-ring w-full px-3 py-2 text-start text-sm focus-visible:outline-none focus-visible:ring-2"
                                @click="picker.selectResult(item)"
                            >
                                {{ item.label }}
                            </button>
                        </li>
                    </ul>
                </div>

                <!-- Map region (SSR-safe via FormClientOnly) -->
                <FormClientOnly :height="config.height" loading-label="Loading map...">
                    <div class="border-fb-border relative w-full overflow-hidden rounded-[var(--radius-fb-card)] border">
                        <div
                            ref="mapContainerEl"
                            role="region"
                            :aria-label="`Map: ${resolvedLabel}`"
                            :style="{ height: config.height }"
                            data-slot="location-map-region"
                            class="bg-fb-surface-muted relative w-full"
                        />

                        <!-- Fixed centre crosshair -->
                        <div
                            aria-hidden="true"
                            class="pointer-events-none absolute inset-0 flex items-center justify-center"
                        >
                            <span class="border-fb-primary bg-fb-primary/20 size-5 rounded-full border-2 shadow-sm" />
                        </div>

                        <!-- Tile error / adapter fallback overlay -->
                        <div
                            v-if="tileError || adapterError"
                            role="status"
                            data-slot="location-tile-error"
                            class="bg-fb-surface/90 text-fb-foreground absolute inset-x-2 bottom-2 rounded-[var(--radius-fb-input)] border border-current/15 px-3 py-2 text-xs shadow-sm"
                        >
                            {{ adapterError ?? 'Map tiles could not load. Coordinate inputs and search remain available.' }}
                        </div>
                    </div>
                </FormClientOnly>

                <p v-if="plainAttribution" class="text-fb-muted text-xs" data-slot="location-attribution">
                    {{ plainAttribution }}
                </p>

                <!-- Accessible button alternatives (WCAG 2.5.7 / 2.1.1) -->
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        :disabled="isControlDisabled"
                        data-slot="location-set-center"
                        class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex items-center rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-xs font-medium disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                        @click="handleSetFromCenter"
                    >
                        Set location to map centre
                    </button>

                    <button
                        v-if="config.allowGeolocation && picker.isSecureContext.value"
                        type="button"
                        :disabled="isControlDisabled || picker.status.value === 'locating'"
                        data-slot="location-locate-me"
                        class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex items-center rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-xs font-medium disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                        @click="picker.locateMe()"
                    >
                        {{ picker.status.value === 'locating' ? 'Locating…' : 'Use my location' }}
                    </button>

                    <button
                        type="button"
                        :aria-expanded="coordsOpen"
                        :aria-controls="coordsPanelId"
                        data-slot="location-coords-toggle"
                        class="fb-touch-target text-fb-primary hover:underline focus-visible:ring-fb-ring inline-flex items-center rounded px-2 py-1.5 text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                        @click="coordsOpen = !coordsOpen"
                    >
                        Enter coordinates
                    </button>

                    <button
                        v-if="picker.value.value && !isControlDisabled"
                        type="button"
                        data-slot="location-clear"
                        class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center rounded px-2 py-1.5 text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                        @click="picker.clear()"
                    >
                        Clear
                    </button>
                </div>

                <!-- Numeric coordinate inputs disclosure -->
                <div
                    v-show="coordsOpen"
                    :id="coordsPanelId"
                    data-slot="location-coords-panel"
                    class="border-fb-border-subtle bg-fb-surface-muted/40 grid grid-cols-1 gap-3 rounded-[var(--radius-fb-input)] border p-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end"
                >
                    <div class="space-y-1">
                        <label :for="latInputId" class="text-fb-foreground block text-xs font-medium">
                            Latitude
                        </label>
                        <input
                            :id="latInputId"
                            v-model="latDraft"
                            type="number"
                            step="any"
                            min="-90"
                            max="90"
                            :aria-invalid="picker.error.value ? 'true' : undefined"
                            :disabled="isControlDisabled"
                            data-slot="location-lat-input"
                            class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:ring-fb-ring w-full rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-sm tabular-nums disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                        />
                    </div>
                    <div class="space-y-1">
                        <label :for="lngInputId" class="text-fb-foreground block text-xs font-medium">
                            Longitude
                        </label>
                        <input
                            :id="lngInputId"
                            v-model="lngDraft"
                            type="number"
                            step="any"
                            min="-180"
                            max="180"
                            :aria-invalid="picker.error.value ? 'true' : undefined"
                            :disabled="isControlDisabled"
                            data-slot="location-lng-input"
                            class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:ring-fb-ring w-full rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-sm tabular-nums disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                        />
                    </div>
                    <button
                        type="button"
                        :disabled="isControlDisabled"
                        data-slot="location-coords-apply"
                        class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-xs font-medium disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                        @click="handleApplyCoordinates"
                    >
                        Apply coordinates
                    </button>
                </div>

                <!-- Selected summary -->
                <p v-if="picker.value.value" class="text-fb-muted text-xs tabular-nums" data-slot="location-selected-summary">
                    {{ viewText }}
                </p>

                <p
                    v-if="picker.error.value"
                    role="alert"
                    data-slot="location-error"
                    class="text-fb-danger text-xs"
                >
                    {{ picker.error.value }}
                </p>

                <p
                    v-if="picker.approximateWarning.value && errors.length === 0"
                    data-state="warning"
                    data-slot="location-approximate-warning"
                    class="text-fb-warning text-xs"
                >
                    {{ picker.approximateWarning.value }}
                </p>

                <p
                    v-if="picker.outOfBoundsHint.value && errors.length === 0 && !picker.error.value"
                    data-state="warning"
                    data-slot="location-bounds-hint"
                    class="text-fb-warning text-xs"
                >
                    {{ picker.outOfBoundsHint.value }}
                </p>

                <span
                    class="sr-only"
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                    data-slot="location-announcement"
                >
                    {{ picker.announcement.value }}
                </span>
            </div>
        </template>
    </FieldWrapper>
</template>
