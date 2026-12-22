import type { LocationConfig, LocationValue, MapAdapter, MapAdapterInstance } from '../../types/fields-additional';

export interface MapAdapterMountOptions {
    onTileError?: () => void;
    onTileLoad?: () => void;
}

interface LeafletLatLng {
    lat: number;
    lng: number;
}

interface LeafletEvent {
    target?: {
        getLatLng?: () => LeafletLatLng;
    };
}

interface LeafletLayer {
    on: (event: string, handler: (event?: LeafletEvent) => void) => LeafletLayer;
    addTo: (map: LeafletMap) => LeafletLayer;
    remove: () => void;
    getLatLng?: () => LeafletLatLng;
    setLatLng?: (coords: [number, number]) => void;
}

interface LeafletMap {
    setView: (center: [number, number], zoom?: number) => LeafletMap;
    getCenter: () => LeafletLatLng;
    on: (event: string, handler: () => void) => LeafletMap;
    off: (event: string, handler: () => void) => LeafletMap;
    remove: () => void;
}

interface LeafletNamespace {
    map: (container: HTMLElement, options?: Record<string, unknown>) => LeafletMap;
    tileLayer: (url: string, options?: Record<string, unknown>) => LeafletLayer;
    marker: (coords: [number, number], options?: Record<string, unknown>) => LeafletLayer;
    default?: LeafletNamespace;
}

interface MapLibreLngLat {
    lat: number;
    lng: number;
}

interface MapLibreMarker {
    setLngLat: (coords: [number, number]) => MapLibreMarker;
    getLngLat: () => MapLibreLngLat;
    addTo: (map: MapLibreMap) => MapLibreMarker;
    on: (event: string, handler: () => void) => MapLibreMarker;
    remove: () => void;
}

interface MapLibreMap {
    setCenter: (coords: [number, number]) => void;
    setZoom: (zoom: number) => void;
    getCenter: () => MapLibreLngLat;
    on: (event: string, handler: () => void) => void;
    off: (event: string, handler: () => void) => void;
    remove: () => void;
}

interface MapLibreNamespace {
    Map: new (options: Record<string, unknown>) => MapLibreMap;
    Marker: new (options?: Record<string, unknown>) => MapLibreMarker;
    default?: MapLibreNamespace;
}

export function isSafeTileUrl(raw: string | undefined): raw is string {
    if (typeof raw !== 'string' || raw.trim().length === 0) {
        return false;
    }
    const trimmed = raw.trim();
    if (/^https?:\/\//i.test(trimmed)) {
        return true;
    }
    return trimmed.startsWith('/') && !trimmed.startsWith('//');
}

export function decodeBasicEntities(raw: string): string {
    return raw
        .replace(/<[^>]*>/g, '')
        .replace(/&copy;/gi, '©')
        .replace(/&reg;/gi, '®')
        .replace(/&trade;/gi, '™')
        .replace(/&amp;/gi, '&')
        .replace(/&lt;/gi, '<')
        .replace(/&gt;/gi, '>')
        .replace(/&quot;/gi, '"')
        .replace(/&#39;/gi, "'")
        .trim();
}

async function loadOptionalModule<T extends object>(specifier: string): Promise<T> {
    const loaded: unknown = await import(/* @vite-ignore */ specifier);
    if (typeof loaded !== 'object' || loaded === null) {
        throw new Error(`Optional map peer "${specifier}" could not be loaded.`);
    }
    return loaded as T;
}

function unwrapDefault<T extends { default?: T }>(mod: T): T {
    return mod.default && typeof mod.default === 'object' ? mod.default : mod;
}

export const LeafletMapAdapter: MapAdapter = {
    name: 'leaflet',
    async mount(
        container: HTMLElement,
        config: LocationConfig,
        initialValue: LocationValue | null,
        // Extra options may be passed by FormLocationPicker when available
    ): Promise<MapAdapterInstance> {
        const rawMod = await loadOptionalModule<LeafletNamespace>('leaflet');
        const L = unwrapDefault(rawMod);

        const initialCenter: [number, number] = initialValue
            ? [initialValue.lat, initialValue.lng]
            : config.center;
        const mapOptions: Record<string, unknown> = {
            center: initialCenter,
            zoom: config.zoom,
            minZoom: config.minZoom,
            maxZoom: config.maxZoom,
            attributionControl: false,
            ...(config.bounds ? { maxBounds: config.bounds } : {}),
        };
        const map = L.map(container, mapOptions);

        let tileLayer: LeafletLayer | null = null;
        if (config.tiles.type === 'raster' && isSafeTileUrl(config.tiles.url)) {
            tileLayer = L.tileLayer(config.tiles.url, {
                maxZoom: config.tiles.maxZoom,
                attribution: decodeBasicEntities(config.tiles.attribution),
            });
            tileLayer.on('tileerror', () => {
                container.dispatchEvent(new CustomEvent('fb-tile-error'));
            });
            tileLayer.on('tileload', () => {
                container.dispatchEvent(new CustomEvent('fb-tile-load'));
            });
            tileLayer.addTo(map);
        }

        let marker: LeafletLayer | null = null;
        const dragHandlers = new Set<(coords: [number, number]) => void>();
        const moveHandlers = new Set<(center: [number, number]) => void>();

        const ensureMarker = (coords: [number, number] | null): void => {
            if (!coords) {
                if (marker) {
                    marker.remove();
                    marker = null;
                }
                return;
            }
            if (marker && typeof marker.setLatLng === 'function') {
                marker.setLatLng(coords);
                return;
            }
            const created = L.marker(coords, { draggable: true });
            created.on('dragend', (evt?: LeafletEvent) => {
                const pos = evt?.target?.getLatLng?.() ?? created.getLatLng?.();
                if (!pos) {
                    return;
                }
                for (const fn of dragHandlers) {
                    fn([pos.lat, pos.lng]);
                }
            });
            created.addTo(map);
            marker = created;
        };

        if (initialValue) {
            ensureMarker([initialValue.lat, initialValue.lng]);
        }

        return {
            setView(center: [number, number], zoom?: number): void {
                map.setView(center, zoom ?? config.zoom);
            },
            getCenter(): [number, number] {
                const c = map.getCenter();
                return [c.lat, c.lng];
            },
            setMarker(coords: [number, number] | null): void {
                ensureMarker(coords);
            },
            onMoveEnd(handler: (center: [number, number]) => void): () => void {
                moveHandlers.add(handler);
                const listener = (): void => {
                    const c = map.getCenter();
                    handler([c.lat, c.lng]);
                };
                map.on('moveend', listener);
                return () => {
                    moveHandlers.delete(handler);
                    map.off('moveend', listener);
                };
            },
            onMarkerDragEnd(handler: (coords: [number, number]) => void): () => void {
                dragHandlers.add(handler);
                return () => {
                    dragHandlers.delete(handler);
                };
            },
            destroy(): void {
                dragHandlers.clear();
                moveHandlers.clear();
                if (marker) {
                    marker.remove();
                    marker = null;
                }
                if (tileLayer) {
                    tileLayer.remove();
                    tileLayer = null;
                }
                map.remove();
            },
        };
    },
};

export const MapLibreMapAdapter: MapAdapter = {
    name: 'maplibre',
    async mount(
        container: HTMLElement,
        config: LocationConfig,
        initialValue: LocationValue | null,
    ): Promise<MapAdapterInstance> {
        const rawMod = await loadOptionalModule<MapLibreNamespace>('maplibre-gl');
        const maplibre = unwrapDefault(rawMod);

        const initialCenter: [number, number] = initialValue
            ? [initialValue.lat, initialValue.lng]
            : config.center;
        const style: Record<string, unknown> | string =
            config.tiles.type === 'vector' && isSafeTileUrl(config.tiles.styleUrl)
                ? config.tiles.styleUrl
                : {
                      version: 8,
                      sources: isSafeTileUrl(config.tiles.url)
                          ? {
                                osm: {
                                    type: 'raster',
                                    tiles: [config.tiles.url],
                                    tileSize: 256,
                                    attribution: decodeBasicEntities(config.tiles.attribution),
                                },
                            }
                          : {},
                      layers: isSafeTileUrl(config.tiles.url)
                          ? [{ id: 'osm-layer', type: 'raster', source: 'osm' }]
                          : [],
                  };

        const map = new maplibre.Map({
            container,
            style,
            center: [initialCenter[1], initialCenter[0]],
            zoom: config.zoom,
            minZoom: config.minZoom,
            maxZoom: config.maxZoom,
            attributionControl: false,
            ...(config.bounds
                ? {
                      maxBounds: [
                          [config.bounds[0][1], config.bounds[0][0]],
                          [config.bounds[1][1], config.bounds[1][0]],
                      ],
                  }
                : {}),
        });

        const handleMapError = (): void => {
            container.dispatchEvent(new CustomEvent('fb-tile-error'));
        };
        map.on('error', handleMapError);

        let marker: MapLibreMarker | null = null;
        const dragHandlers = new Set<(coords: [number, number]) => void>();

        const ensureMarker = (coords: [number, number] | null): void => {
            if (!coords) {
                if (marker) {
                    marker.remove();
                    marker = null;
                }
                return;
            }
            if (marker) {
                marker.setLngLat([coords[1], coords[0]]);
                return;
            }
            const created = new maplibre.Marker({ draggable: true }).setLngLat([
                coords[1],
                coords[0],
            ]);
            created.on('dragend', () => {
                const pos = created.getLngLat();
                for (const fn of dragHandlers) {
                    fn([pos.lat, pos.lng]);
                }
            });
            created.addTo(map);
            marker = created;
        };

        if (initialValue) {
            ensureMarker([initialValue.lat, initialValue.lng]);
        }

        return {
            setView(center: [number, number], zoom?: number): void {
                map.setCenter([center[1], center[0]]);
                if (zoom !== undefined) {
                    map.setZoom(zoom);
                }
            },
            getCenter(): [number, number] {
                const c = map.getCenter();
                return [c.lat, c.lng];
            },
            setMarker(coords: [number, number] | null): void {
                ensureMarker(coords);
            },
            onMoveEnd(handler: (center: [number, number]) => void): () => void {
                const listener = (): void => {
                    const c = map.getCenter();
                    handler([c.lat, c.lng]);
                };
                map.on('moveend', listener);
                return () => {
                    map.off('moveend', listener);
                };
            },
            onMarkerDragEnd(handler: (coords: [number, number]) => void): () => void {
                dragHandlers.add(handler);
                return () => {
                    dragHandlers.delete(handler);
                };
            },
            destroy(): void {
                dragHandlers.clear();
                map.off('error', handleMapError);
                if (marker) {
                    marker.remove();
                    marker = null;
                }
                map.remove();
            },
        };
    },
};

const adapterRegistry = new Map<string, MapAdapter>([
    [LeafletMapAdapter.name, LeafletMapAdapter],
    [MapLibreMapAdapter.name, MapLibreMapAdapter],
]);

export function registerMapAdapter(adapter: MapAdapter): void {
    if (adapter.name.trim().length > 0) {
        adapterRegistry.set(adapter.name.trim(), adapter);
    }
}

export function getMapAdapter(name: string): MapAdapter | null {
    return adapterRegistry.get(name) ?? null;
}

function isMapAdapterLike(value: unknown): value is MapAdapter {
    return (
        typeof value === 'object' &&
        value !== null &&
        typeof (value as { name?: unknown }).name === 'string' &&
        typeof (value as { mount?: unknown }).mount === 'function'
    );
}

/**
 * Resolves a map adapter from FormBuilderRegistry (when extended in Wave 4E-T13)
 * before falling back to the plugin's local adapter registry.
 */
export function resolveMapAdapterFromRegistry(
    registry: object | null | undefined,
    name: string,
): MapAdapter | null {
    if (registry) {
        const resolver = Reflect.get(registry, 'resolveMapAdapter');
        if (typeof resolver === 'function') {
            const resolved: unknown = resolver.call(registry, name);
            if (isMapAdapterLike(resolved)) {
                return resolved;
            }
        }
        const adaptersMap = Reflect.get(registry, 'mapAdapters');
        if (adaptersMap instanceof Map) {
            const found: unknown = adaptersMap.get(name);
            if (isMapAdapterLike(found)) {
                return found;
            }
        }
        const componentsMap = Reflect.get(registry, 'components');
        if (componentsMap instanceof Map) {
            const keyed: unknown = componentsMap.get('map-adapter');
            if (isMapAdapterLike(keyed)) {
                return keyed;
            }
        }
    }
    return getMapAdapter(name);
}
