import type { FieldSchema, OptionItem, RemoteOptionsMeta } from './schema';

// ---------------------------------------------------------------------------
// Shared / E07 §0
// ---------------------------------------------------------------------------

export type WireNormalizedMap = Record<string, unknown>;

export interface ClientOnlyProps {
    height?: string | number;
    loadingLabel?: string;
    id?: string;
}

// ---------------------------------------------------------------------------
// Tier 1: TreeSelect (E07 §4)
// ---------------------------------------------------------------------------

export type TreeSelectable = 'any' | 'leaf_only';

export type TreeStoreStrategy = 'leaves' | 'ancestors' | 'all';

export interface TreePathSegment {
    value: string | number;
    label: string;
}

export interface TreeOptionItem extends OptionItem {
    hasChildren?: boolean;
    selectable?: boolean;
    children?: TreeOptionItem[] | null;
    path?: TreePathSegment[] | null;
}

export interface TreeSelectConfig {
    multiple: boolean;
    selectable: TreeSelectable;
    cascade: boolean;
    storeStrategy: TreeStoreStrategy;
    lazy: boolean;
    expandToLevel: number;
    showPath: boolean;
    virtualizeAbove?: number;
    maxItems?: number | null;
}

export interface TreeSelectSchema extends FieldSchema {
    component: 'tree-select';
    tree: TreeSelectConfig;
    options: TreeOptionItem[];
}

export interface TreeOptionsResponse {
    data: TreeOptionItem[];
    selected?: TreeOptionItem[];
    meta: RemoteOptionsMeta;
}

// ---------------------------------------------------------------------------
// Tier 1: Calendar Units (E07 §9)
// ---------------------------------------------------------------------------

export type DurationUnit =
    | 'years'
    | 'months'
    | 'weeks'
    | 'days'
    | 'hours'
    | 'minutes'
    | 'seconds';

export type DurationStorage = 'seconds' | 'iso8601';

export type DurationWire = Partial<Record<DurationUnit, number>>;

export interface DurationConfig {
    units: DurationUnit[];
    storeAs: DurationStorage;
    min: number | string | null;
    max: number | string | null;
    steps: Partial<Record<DurationUnit, number>>;
    normalizeOnBlur?: boolean;
}

export interface DurationSchema extends FieldSchema {
    component: 'duration';
    duration: DurationConfig;
}

export interface MonthConfig {
    min: string | null;
    max: string | null;
    native: boolean;
}

export interface MonthSchema extends FieldSchema {
    component: 'month';
    month: MonthConfig;
}

export interface YearConfig {
    min: number;
    max: number;
    descending: boolean;
}

export interface YearSchema extends FieldSchema {
    component: 'year';
    year: YearConfig;
}

export type FirstDayOfWeek = 0 | 1 | 2 | 3 | 4 | 5 | 6;

export interface WeekConfig {
    min: string | null;
    max: string | null;
    showDateRange: boolean;
    firstDayOfWeek: FirstDayOfWeek;
}

export interface WeekSchema extends FieldSchema {
    component: 'week';
    week: WeekConfig;
}

// ---------------------------------------------------------------------------
// Tier 1: UnitNumberInput (E07 §11)
// ---------------------------------------------------------------------------

export type UnitDimension =
    | 'length'
    | 'mass'
    | 'volume'
    | 'temperature'
    | 'area'
    | 'speed'
    | 'data'
    | 'time';

export interface UnitDefinition {
    key: string;
    dimension: UnitDimension | (string & {});
    factor: number;
    offset: number;
    symbol: string;
    label: string;
    labelKey?: string;
}

export interface UnitRegistryFile {
    version: number;
    dimensions: Record<string, { base: string }>;
    units: UnitDefinition[];
}

export interface UnitDisplayFromConfig {
    path: string;
    map: Record<string, string>;
}

export interface UnitNumberConfig {
    units: UnitDefinition[];
    storageUnit: UnitDefinition;
    displayUnit: string;
    displayUnitFrom: UnitDisplayFromConfig | null;
    precision: Record<string, number>;
    storagePrecision: number;
    min: number | null;
    max: number | null;
    rememberUnit?: boolean;
}

export interface UnitNumberSchema extends FieldSchema {
    component: 'unit-number';
    unitNumber: UnitNumberConfig;
}

export interface UnitNumberWire {
    value: number | string | null;
    unit: string;
}

// ---------------------------------------------------------------------------
// Tier 1: MorphToSelect (E07 §12)
// ---------------------------------------------------------------------------

export type MorphTypeSelectComponent = 'select' | 'segmented-control' | 'radio-group';

export interface MorphTypeOption {
    key: string;
    label: string;
    icon?: string;
    searchable: boolean;
    minChars: number;
}

export interface MorphToValue {
    type: string;
    id: string | number;
}

export interface MorphToSelectConfig {
    types: MorphTypeOption[];
    typeSelectComponent: MorphTypeSelectComponent;
    endpoint: string;
    hydratedSelected: OptionItem | null;
}

export interface MorphToSelectSchema extends FieldSchema {
    component: 'morph-to-select';
    morph: MorphToSelectConfig;
}

// ---------------------------------------------------------------------------
// Tier 2: PhoneInput (E07 §3 — consumed by @eidos/laravel-forms/plugins/phone)
// ---------------------------------------------------------------------------

export type PhoneDisplayFormat = 'international' | 'national';

export interface PhoneConfig {
    defaultCountry: string | null;
    countries: string[] | null;
    excludeCountries: string[] | null;
    preferredCountries: string[];
    displayFormat: PhoneDisplayFormat;
    showCountryPicker: boolean;
    extensionPath: string | null;
    defaultCountryFrom?: string | null;
    flags?: 'emoji' | 'iso' | 'icon';
    clientMetadata?: 'min' | 'max';
}

export interface PhoneFieldSchema extends FieldSchema {
    component: 'phone';
    phone: PhoneConfig;
}

export interface PhoneWireValue {
    input: string;
    country: string | null;
}

// ---------------------------------------------------------------------------
// Tier 2: AddressAutocomplete / AddressSearch (E07 §5 — plugins/address)
// ---------------------------------------------------------------------------

export type AddressPart =
    | 'line_1'
    | 'line_2'
    | 'line_3'
    | 'locality'
    | 'dependent_locality'
    | 'administrative_area'
    | 'postal_code'
    | 'country_code'
    | 'organization'
    | 'formatted';

export interface AddressSuggestion {
    id: string;
    label: string;
    description?: string | null;
    type: 'address' | 'container';
}

export interface AddressSuggestResponse {
    data: AddressSuggestion[];
}

export interface AddressRetrieveResponse {
    values: Record<string, unknown>;
    meta?: {
        requiresConfirmation?: boolean;
        provider?: string;
        country?: string | null;
        [key: string]: unknown;
    };
}

export interface AddressSearchConfig {
    provider: string;
    suggestEndpoint: string;
    retrieveEndpoint: string;
    countries: string[];
    countryFrom: string | null;
    types: string[];
    mapsTo: Record<string, string>;
    overwriteDirty: boolean;
    manualEntryLabel: string;
    minChars?: number;
    debounceMs?: number;
}

export interface AddressSearchSchema extends FieldSchema {
    component: 'address-search';
    address: AddressSearchConfig;
}

// ---------------------------------------------------------------------------
// Tier 2: LocationPicker (E07 §6 — plugins/location)
// ---------------------------------------------------------------------------

export interface LocationValue {
    lat: number;
    lng: number;
    accuracy?: number;
    label?: string;
}

export interface LocationTilesConfig {
    type: 'raster' | 'vector';
    url?: string;
    styleUrl?: string;
    attribution: string;
    maxZoom: number;
}

export interface LocationConfig {
    center: [number, number];
    zoom: number;
    minZoom: number;
    maxZoom: number;
    bounds: [[number, number], [number, number]] | null;
    precision: number;
    allowGeolocation: boolean;
    searchable: boolean;
    reverseGeocode: boolean;
    tiles: LocationTilesConfig;
    geocodeEndpoint: string | null;
    reverseEndpoint: string | null;
    height: string;
    adapter?: string;
}

export interface LocationFieldSchema extends FieldSchema {
    component: 'location';
    location: LocationConfig;
}

export interface GeocodeResult {
    lat: number;
    lng: number;
    label: string;
    address?: Record<string, unknown> | null;
}

export interface GeocodeResponse {
    data: GeocodeResult[];
}

export interface ReverseGeocodeResponse {
    result: GeocodeResult | null;
}

export interface MapAdapterInstance {
    setView: (center: [number, number], zoom?: number) => void;
    getCenter: () => [number, number];
    setMarker: (coords: [number, number] | null) => void;
    onMoveEnd?: (handler: (center: [number, number]) => void) => () => void;
    onMarkerDragEnd?: (handler: (coords: [number, number]) => void) => () => void;
    destroy: () => void;
}

export interface MapAdapter {
    name: string;
    mount: (
        container: HTMLElement,
        config: LocationConfig,
        initialValue: LocationValue | null,
    ) => Promise<MapAdapterInstance> | MapAdapterInstance;
}

// ---------------------------------------------------------------------------
// Tier 2: PaymentField (E07 §7 — plugins/payment-stripe)
// ---------------------------------------------------------------------------

export type PaymentStatus =
    | 'creating'
    | 'requires_payment_method'
    | 'requires_confirmation'
    | 'requires_action'
    | 'processing'
    | 'requires_capture'
    | 'succeeded'
    | 'canceled'
    | 'failed'
    | 'refunded'
    | 'partially_refunded'
    | 'disputed';

export type PaymentUiState =
    | 'loading'
    | 'ready'
    | 'processing'
    | 'requires_action'
    | 'succeeded'
    | 'failed'
    | 'not_required';

export type PaymentFieldValue =
    | { paymentId: string; intentId: string }
    | { status: 'not_required' }
    | null;

export interface PaymentClientConfig {
    publishableKey: string;
    locale?: string;
    stripeAccount?: string;
}

export interface PaymentAmountConfig {
    formula: string | null;
    dependencies: string[];
    quoted: boolean;
    exponent: number;
}

export interface PaymentConfig {
    gateway: 'stripe' | (string & {});
    client: PaymentClientConfig;
    currency: string;
    amount: PaymentAmountConfig;
    quoteEndpoint: string;
    intentEndpoint: string;
    returnUrl: string | null;
    allowRedirects: boolean;
    captureLater: boolean;
    lockAmountInputs: boolean;
}

export interface PaymentFieldSchema extends FieldSchema {
    component: 'payment';
    payment: PaymentConfig;
}

export interface PaymentQuoteResponse {
    amount: number;
    currency: string;
    formatted: string;
    required: boolean;
}

export type PaymentIntentResponse =
    | {
          required: false;
      }
    | {
          required?: true;
          paymentId: string;
          intentId?: string;
          clientSecret: string;
          amount: number;
          currency: string;
          status: PaymentStatus;
          returnUrl?: string | null;
      };

// ---------------------------------------------------------------------------
// Tier 2: CodeEditor (E07 §8 — plugins/code-editor)
// ---------------------------------------------------------------------------

export type CodeLanguage =
    | 'json'
    | 'sql'
    | 'yaml'
    | 'javascript'
    | 'html'
    | 'css'
    | 'markdown'
    | 'php'
    | 'python'
    | 'xml'
    | 'plaintext';

export interface CodeEditorConfig {
    language: CodeLanguage;
    lineNumbers: boolean;
    minLines: number;
    maxLines: number;
    tabSize: number;
    indentWithTab: boolean;
    maxBytes: number;
    storeDecoded: boolean;
}

export interface CodeEditorSchema extends FieldSchema {
    component: 'code';
    code: CodeEditorConfig;
}

export interface CodeLintDiagnostic {
    from: number;
    to: number;
    severity: 'error' | 'warning' | 'info';
    message: string;
}

// ---------------------------------------------------------------------------
// Tier 2: RecurrenceField (E07 §10 — plugins/recurrence)
// ---------------------------------------------------------------------------

export type RecurrenceFrequency = 'hourly' | 'daily' | 'weekly' | 'monthly' | 'yearly';

export type RecurrenceStorage = 'object' | 'icalendar';

export interface RecurrenceValue {
    dtstart: string;
    tzid: string | null;
    allDay: boolean;
    rrule: string;
    exdates?: string[];
}

export interface RecurrenceConfig {
    frequencies: RecurrenceFrequency[];
    timezone: string;
    allDay: boolean;
    allowExceptions: boolean;
    allowInfinite: boolean;
    maxOccurrences: number;
    previewCount: number;
    allowCustomRule: boolean;
    storeAs: RecurrenceStorage;
}

export interface RecurrenceSchema extends FieldSchema {
    component: 'recurrence';
    recurrence: RecurrenceConfig;
}
