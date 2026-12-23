export interface CountryPhoneMetadata {
    readonly iso: string;
    readonly dialCode: string;
    readonly trunkPrefix: string;
    readonly minLength: number;
    readonly maxLength: number;
    readonly exampleNational: string;
    readonly formatGroups: readonly number[];
    readonly preferredForDialCode?: boolean;
}

type CountryTuple = readonly [
    iso: string,
    dialCode: string,
    trunkPrefix: string,
    minLength: number,
    maxLength: number,
    exampleNational: string,
    formatGroups: readonly number[],
    preferredForDialCode?: boolean,
];

const RAW_COUNTRY_DATA: readonly CountryTuple[] = [
    ['GB', '44', '0', 9, 10, '07400 123456', [4, 6], true],
    ['GG', '44', '0', 10, 10, '07781 123456', [4, 6]],
    ['JE', '44', '0', 10, 10, '07797 712345', [4, 6]],
    ['IM', '44', '0', 10, 10, '07624 123456', [4, 6]],
    ['US', '1', '1', 10, 10, '(415) 555-2671', [3, 3, 4], true],
    ['CA', '1', '1', 10, 10, '(416) 555-0199', [3, 3, 4]],
    ['PR', '1', '1', 10, 10, '(787) 234-5678', [3, 3, 4]],
    ['BS', '1', '1', 10, 10, '(242) 359-1234', [3, 3, 4]],
    ['BB', '1', '1', 10, 10, '(246) 250-1234', [3, 3, 4]],
    ['BM', '1', '1', 10, 10, '(441) 370-1234', [3, 3, 4]],
    ['KY', '1', '1', 10, 10, '(345) 323-1234', [3, 3, 4]],
    ['DO', '1', '1', 10, 10, '(809) 234-5678', [3, 3, 4]],
    ['JM', '1', '1', 10, 10, '(876) 210-1234', [3, 3, 4]],
    ['TT', '1', '1', 10, 10, '(868) 291-1234', [3, 3, 4]],
    ['IE', '353', '0', 7, 9, '085 012 3456', [2, 3, 4]],
    ['FR', '33', '0', 9, 9, '06 12 34 56 78', [1, 2, 2, 2, 2]],
    ['DE', '49', '0', 6, 12, '01512 3456789', [4, 7]],
    ['ES', '34', '', 9, 9, '612 34 56 78', [3, 2, 2, 2]],
    ['IT', '39', '', 6, 11, '312 345 6789', [3, 3, 4]],
    ['PT', '351', '', 9, 9, '912 345 678', [3, 3, 3]],
    ['NL', '31', '0', 9, 9, '06 12345678', [1, 8]],
    ['BE', '32', '0', 8, 9, '0470 12 34 56', [3, 2, 2, 2]],
    ['LU', '352', '', 4, 11, '628 123 456', [3, 3, 3]],
    ['CH', '41', '0', 9, 9, '078 123 45 67', [2, 3, 2, 2]],
    ['AT', '43', '0', 4, 13, '0664 123456', [3, 6]],
    ['SE', '46', '0', 6, 10, '070-123 45 67', [2, 3, 2, 2]],
    ['NO', '47', '', 8, 8, '406 12 345', [3, 2, 3]],
    ['DK', '45', '', 8, 8, '32 12 34 56', [2, 2, 2, 2]],
    ['FI', '358', '0', 5, 11, '041 2345678', [2, 7]],
    ['IS', '354', '', 7, 7, '611 1234', [3, 4]],
    ['PL', '48', '', 9, 9, '512 345 678', [3, 3, 3]],
    ['CZ', '420', '', 9, 9, '601 123 456', [3, 3, 3]],
    ['SK', '421', '0', 9, 9, '0912 123 456', [3, 3, 3]],
    ['HU', '36', '06', 8, 9, '06 20 123 4567', [2, 3, 4]],
    ['RO', '40', '0', 9, 9, '0712 034 567', [3, 3, 3]],
    ['BG', '359', '0', 7, 9, '048 123 456', [2, 3, 3]],
    ['GR', '30', '', 10, 10, '691 234 5678', [3, 3, 4]],
    ['HR', '385', '0', 8, 9, '092 123 4567', [2, 3, 4]],
    ['SI', '386', '0', 8, 8, '031 234 567', [2, 3, 3]],
    ['RS', '381', '0', 6, 10, '060 1234567', [2, 7]],
    ['UA', '380', '0', 9, 9, '050 123 4567', [2, 3, 4]],
    ['RU', '7', '8', 10, 10, '8 (912) 345-67-89', [3, 3, 2, 2], true],
    ['KZ', '7', '8', 10, 10, '8 (771) 000 9998', [3, 3, 4]],
    ['CY', '357', '', 8, 8, '96 123456', [2, 6]],
    ['MT', '356', '', 8, 8, '9696 1234', [4, 4]],
    ['EE', '372', '', 7, 8, '5123 4567', [4, 4]],
    ['LV', '371', '', 8, 8, '21 234 567', [2, 3, 3]],
    ['LT', '370', '8', 8, 8, '8 (612) 34567', [3, 5]],
    ['MD', '373', '0', 8, 8, '0621 12 345', [3, 2, 3]],
    ['GE', '995', '0', 9, 9, '555 12 34 56', [3, 2, 2, 2]],
    ['AM', '374', '0', 8, 8, '077 123456', [2, 6]],
    ['AZ', '994', '0', 9, 9, '040 123 45 67', [2, 3, 2, 2]],
    ['UZ', '998', '', 9, 9, '91 234 56 78', [2, 3, 2, 2]],
    ['TR', '90', '0', 10, 10, '0501 234 56 78', [3, 3, 2, 2]],
    ['IL', '972', '0', 8, 9, '050-234-5678', [2, 3, 4]],
    ['AE', '971', '0', 8, 9, '050 123 4567', [2, 3, 4]],
    ['SA', '966', '0', 9, 9, '051 234 5678', [2, 3, 4]],
    ['QA', '974', '', 8, 8, '3312 3456', [4, 4]],
    ['KW', '965', '', 8, 8, '500 12345', [3, 5]],
    ['BH', '973', '', 8, 8, '3600 1234', [4, 4]],
    ['OM', '968', '', 8, 8, '9212 3456', [4, 4]],
    ['JO', '962', '0', 8, 9, '07 9012 3456', [1, 4, 4]],
    ['LB', '961', '0', 7, 8, '71 123 456', [2, 3, 3]],
    ['IQ', '964', '0', 8, 10, '0791 234 5678', [3, 3, 4]],
    ['IR', '98', '0', 10, 10, '0912 345 6789', [3, 3, 4]],
    ['EG', '20', '0', 8, 10, '0100 123 4567', [3, 3, 4]],
    ['MA', '212', '0', 9, 9, '0650-123456', [3, 6]],
    ['DZ', '213', '0', 8, 9, '0551 23 45 67', [3, 2, 2, 2]],
    ['TN', '216', '', 8, 8, '20 123 456', [2, 3, 3]],
    ['ZA', '27', '0', 9, 9, '071 123 4567', [2, 3, 4]],
    ['NG', '234', '0', 7, 10, '0802 123 4567', [3, 3, 4]],
    ['KE', '254', '0', 9, 9, '0712 123456', [3, 6]],
    ['GH', '233', '0', 9, 9, '023 123 4567', [2, 3, 4]],
    ['ET', '251', '0', 9, 9, '091 123 4567', [2, 3, 4]],
    ['TZ', '255', '0', 9, 9, '0621 234 567', [3, 3, 3]],
    ['UG', '256', '0', 9, 9, '0712 345678', [3, 6]],
    ['SN', '221', '', 9, 9, '70 123 45 67', [2, 3, 2, 2]],
    ['CI', '225', '', 10, 10, '01 23 45 67 89', [2, 2, 2, 2, 2]],
    ['CM', '237', '', 9, 9, '6 71 23 45 67', [1, 2, 2, 2, 2]],
    ['AO', '244', '', 9, 9, '923 123 456', [3, 3, 3]],
    ['MZ', '258', '', 8, 9, '82 123 4567', [2, 3, 4]],
    ['ZW', '263', '0', 9, 9, '071 234 5678', [2, 3, 4]],
    ['BW', '267', '', 7, 8, '71 123 456', [2, 3, 3]],
    ['MU', '230', '', 7, 8, '5251 2345', [4, 4]],
    ['IN', '91', '0', 10, 10, '081234 56789', [5, 5]],
    ['PK', '92', '0', 10, 10, '0301 2345678', [3, 7]],
    ['BD', '880', '0', 10, 10, '01812-345678', [4, 6]],
    ['LK', '94', '0', 9, 9, '071 234 5678', [2, 3, 4]],
    ['NP', '977', '0', 8, 10, '0984-123456', [3, 6]],
    ['CN', '86', '0', 7, 11, '131 2345 6789', [3, 4, 4]],
    ['HK', '852', '', 8, 8, '5123 4567', [4, 4]],
    ['TW', '886', '0', 8, 9, '0912 345 678', [3, 3, 3]],
    ['MO', '853', '', 8, 8, '6612 3456', [4, 4]],
    ['JP', '81', '0', 9, 10, '090-1234-5678', [2, 4, 4]],
    ['KR', '82', '0', 8, 11, '010-2000-0000', [2, 4, 4]],
    ['SG', '65', '', 8, 8, '8123 4567', [4, 4]],
    ['MY', '60', '0', 8, 10, '012-345 6789', [2, 3, 4]],
    ['TH', '66', '0', 8, 9, '081 234 5678', [2, 3, 4]],
    ['VN', '84', '0', 9, 10, '091 234 56 78', [2, 3, 2, 2]],
    ['PH', '63', '0', 10, 10, '0905 123 4567', [3, 3, 4]],
    ['ID', '62', '0', 7, 12, '0812-345-678', [3, 3, 4]],
    ['MM', '95', '0', 6, 10, '09 212 3456', [1, 3, 4]],
    ['KH', '855', '0', 8, 9, '091 234 567', [2, 3, 3]],
    ['LA', '856', '0', 8, 10, '020 23 123 456', [2, 2, 3, 3]],
    ['BN', '673', '', 7, 7, '712 3456', [3, 4]],
    ['AU', '61', '0', 9, 9, '0412 345 678', [3, 3, 3], true],
    ['NZ', '64', '0', 8, 10, '021 123 4567', [2, 3, 4]],
    ['FJ', '679', '', 7, 7, '701 2345', [3, 4]],
    ['PG', '675', '', 7, 8, '7012 3456', [4, 4]],
    ['WS', '685', '', 5, 7, '72 12345', [2, 5]],
    ['TO', '676', '', 5, 7, '771 5123', [3, 4]],
    ['VU', '678', '', 5, 7, '591 2345', [3, 4]],
    ['BR', '55', '0', 10, 11, '(11) 96123-4567', [2, 5, 4]],
    ['MX', '52', '', 10, 10, '222 123 4567', [3, 3, 4]],
    ['AR', '54', '0', 10, 11, '011 15-2345-6789', [2, 4, 4]],
    ['CL', '56', '', 9, 9, '2 2123 4567', [1, 4, 4]],
    ['CO', '57', '', 10, 10, '321 1234567', [3, 7]],
    ['PE', '51', '0', 8, 9, '912 345 678', [3, 3, 3]],
    ['UY', '598', '0', 8, 8, '094 231 234', [2, 3, 3]],
    ['EC', '593', '0', 8, 9, '099 123 4567', [2, 3, 4]],
    ['VE', '58', '0', 10, 10, '0412-1234567', [3, 7]],
    ['CR', '506', '', 8, 8, '8312 3456', [4, 4]],
    ['PA', '507', '', 7, 8, '6123-4567', [4, 4]],
    ['BZ', '501', '', 7, 7, '622-1234', [3, 4]],
    ['GT', '502', '', 8, 8, '5123 4567', [4, 4]],
    ['HN', '504', '', 8, 8, '9123-4567', [4, 4]],
    ['SV', '503', '', 8, 8, '7012 3456', [4, 4]],
    ['NI', '505', '', 8, 8, '8123 4567', [4, 4]],
    ['BO', '591', '0', 8, 8, '71234567', [4, 4]],
    ['PY', '595', '0', 8, 9, '0961 456789', [3, 6]],
];

export const PHONE_COUNTRIES: readonly CountryPhoneMetadata[] = RAW_COUNTRY_DATA.map(
    ([iso, dialCode, trunkPrefix, minLength, maxLength, exampleNational, formatGroups, preferredForDialCode]) => ({
        iso,
        dialCode,
        trunkPrefix,
        minLength,
        maxLength,
        exampleNational,
        formatGroups,
        ...(preferredForDialCode ? { preferredForDialCode: true } : {}),
    }),
);

const COUNTRY_BY_ISO = new Map<string, CountryPhoneMetadata>(
    PHONE_COUNTRIES.map((entry) => [entry.iso, entry]),
);

const DIAL_CODE_GROUPS = new Map<string, CountryPhoneMetadata[]>();
for (const entry of PHONE_COUNTRIES) {
    const existing = DIAL_CODE_GROUPS.get(entry.dialCode) ?? [];
    existing.push(entry);
    DIAL_CODE_GROUPS.set(entry.dialCode, existing);
}

const SORTED_DIAL_CODES = [...DIAL_CODE_GROUPS.keys()].sort((a, b) => b.length - a.length);

const CA_NANP_AREA_CODES = new Set<string>([
    '204', '226', '236', '249', '250', '263', '289', '306', '343', '354', '365', '367',
    '368', '382', '387', '403', '416', '418', '428', '431', '437', '438', '450', '468',
    '474', '506', '514', '519', '548', '579', '581', '584', '587', '604', '613', '639',
    '647', '672', '683', '705', '709', '742', '753', '778', '780', '782', '807', '819',
    '825', '867', '873', '879', '902', '905', '942',
]);

export interface LocalizedCountryOption extends CountryPhoneMetadata {
    name: string;
    flagEmoji: string;
    searchText: string;
}

export interface LibPhoneNumberParsed {
    number: string;
    country?: string;
    isPossible: () => boolean;
    isValid: () => boolean;
    formatInternational: () => string;
    formatNational: () => string;
}

export interface LibPhoneNumberAsYouType {
    input: (text: string) => string;
    getCountry: () => string | undefined;
}

export interface LibPhoneNumberModule {
    parsePhoneNumberFromString?: (
        text: string,
        defaultCountry?: string,
    ) => LibPhoneNumberParsed | undefined;
    AsYouType?: new (defaultCountry?: string) => LibPhoneNumberAsYouType;
    getExampleNumber?: (
        country: string,
        examples: Record<string, unknown>,
    ) => { formatNational: () => string } | undefined;
}

const optionalModuleCache = new Map<string, Promise<LibPhoneNumberModule | null>>();

export function loadLibPhoneNumber(
    metadata: 'min' | 'max' = 'min',
): Promise<LibPhoneNumberModule | null> {
    const key = metadata === 'max' ? 'libphonenumber-js/max' : 'libphonenumber-js/min';
    const existing = optionalModuleCache.get(key);
    if (existing) {
        return existing;
    }
    const loader = (async (): Promise<LibPhoneNumberModule | null> => {
        try {
            const loaded: unknown = await import(/* @vite-ignore */ key);
            if (typeof loaded === 'object' && loaded !== null) {
                return loaded as LibPhoneNumberModule;
            }
            return null;
        } catch {
            return null;
        }
    })();
    optionalModuleCache.set(key, loader);
    return loader;
}

export function isIsoAlpha2(value: unknown): value is string {
    return typeof value === 'string' && /^[A-Za-z]{2}$/.test(value.trim());
}

export function normalizeIsoCode(value: string | null | undefined): string | null {
    if (!isIsoAlpha2(value)) {
        return null;
    }
    const upper = value.trim().toUpperCase();
    return COUNTRY_BY_ISO.has(upper) ? upper : null;
}

export function getCountryMetadata(iso: string | null | undefined): CountryPhoneMetadata | null {
    const normalized = normalizeIsoCode(iso);
    return normalized ? (COUNTRY_BY_ISO.get(normalized) ?? null) : null;
}

export function isoToFlagEmoji(iso: string): string {
    if (!/^[A-Za-z]{2}$/.test(iso)) {
        return '';
    }
    const upper = iso.toUpperCase();
    const first = upper.codePointAt(0);
    const second = upper.codePointAt(1);
    if (first === undefined || second === undefined) {
        return '';
    }
    return String.fromCodePoint(first + 0x1f1a5, second + 0x1f1a5);
}

export function getCountryDisplayName(iso: string, locale?: string): string {
    const upper = iso.toUpperCase();
    try {
        const display = new Intl.DisplayNames(locale ? [locale] : undefined, {
            type: 'region',
        });
        const label = display.of(upper);
        if (typeof label === 'string' && label.length > 0) {
            return label;
        }
    } catch {
        // Intl.DisplayNames fallback for restricted environments
    }
    return upper;
}

export function buildLocalizedCountries(options: {
    locale?: string;
    countries?: readonly string[] | null;
    excludeCountries?: readonly string[] | null;
    preferredCountries?: readonly string[];
}): LocalizedCountryOption[] {
    const allowSet =
        Array.isArray(options.countries) && options.countries.length > 0
            ? new Set(
                  options.countries
                      .map((c) => c.trim().toUpperCase())
                      .filter((c) => c.length === 2),
              )
            : null;
    const excludeSet =
        !allowSet && Array.isArray(options.excludeCountries) && options.excludeCountries.length > 0
            ? new Set(
                  options.excludeCountries
                      .map((c) => c.trim().toUpperCase())
                      .filter((c) => c.length === 2),
              )
            : null;
    const preferredOrder = (options.preferredCountries ?? [])
        .map((c) => c.trim().toUpperCase())
        .filter((c) => COUNTRY_BY_ISO.has(c));
    const preferredRank = new Map<string, number>();
    preferredOrder.forEach((iso, idx) => {
        if (!preferredRank.has(iso)) {
            preferredRank.set(iso, idx);
        }
    });

    const filtered = PHONE_COUNTRIES.filter((entry) => {
        if (allowSet && !allowSet.has(entry.iso)) {
            return false;
        }
        if (excludeSet && excludeSet.has(entry.iso)) {
            return false;
        }
        return true;
    });

    const localized: LocalizedCountryOption[] = filtered.map((entry) => {
        const name = getCountryDisplayName(entry.iso, options.locale);
        return {
            ...entry,
            name,
            flagEmoji: isoToFlagEmoji(entry.iso),
            searchText: `${name} ${entry.iso} +${entry.dialCode} ${entry.dialCode}`.toLowerCase(),
        };
    });

    let collator: Intl.Collator | null = null;
    try {
        collator = new Intl.Collator(options.locale ? [options.locale] : undefined, {
            sensitivity: 'base',
        });
    } catch {
        collator = null;
    }

    localized.sort((a, b) => {
        const rankA = preferredRank.get(a.iso);
        const rankB = preferredRank.get(b.iso);
        if (rankA !== undefined && rankB !== undefined) {
            return rankA - rankB;
        }
        if (rankA !== undefined) {
            return -1;
        }
        if (rankB !== undefined) {
            return 1;
        }
        return collator ? collator.compare(a.name, b.name) : a.name.localeCompare(b.name);
    });

    return localized;
}

const EXTENSION_RE = /(?:(?:\s*(?:ext\.?|x|#|extension)\s*)|;\s*ext=)(\d{1,10})\s*$/i;

export function extractPhoneExtension(raw: string): {
    number: string;
    extension: string | null;
} {
    const match = EXTENSION_RE.exec(raw);
    if (!match || match[1] === undefined) {
        return { number: raw, extension: null };
    }
    return {
        number: raw.slice(0, match.index).trim(),
        extension: match[1],
    };
}

export function stripToDigits(value: string): string {
    return value.replace(/\D+/g, '');
}

export function normalizeInternationalPrefix(raw: string): string {
    const trimmed = raw.trim();
    if (trimmed.startsWith('+')) {
        return `+${stripToDigits(trimmed)}`;
    }
    if (trimmed.startsWith('00')) {
        const rest = stripToDigits(trimmed.slice(2));
        return rest.length > 0 ? `+${rest}` : '';
    }
    return stripToDigits(trimmed);
}

export function detectCountryFromPlusInput(
    raw: string,
    currentCountry?: string | null,
    preferredCountries: readonly string[] = [],
): CountryPhoneMetadata | null {
    const normalized = normalizeInternationalPrefix(raw);
    if (!normalized.startsWith('+')) {
        return null;
    }
    const digits = normalized.slice(1);
    if (digits.length === 0) {
        return null;
    }

    for (const code of SORTED_DIAL_CODES) {
        if (!digits.startsWith(code)) {
            continue;
        }
        const candidates = DIAL_CODE_GROUPS.get(code);
        if (!candidates || candidates.length === 0) {
            continue;
        }
        if (code === '1' && digits.length >= 4) {
            const npa = digits.slice(1, 4);
            if (CA_NANP_AREA_CODES.has(npa)) {
                return COUNTRY_BY_ISO.get('CA') ?? candidates[0] ?? null;
            }
        }
        if (currentCountry) {
            const upperCurrent = currentCountry.toUpperCase();
            const currentMatch = candidates.find((c) => c.iso === upperCurrent);
            if (currentMatch) {
                return currentMatch;
            }
        }
        for (const pref of preferredCountries) {
            const upperPref = pref.toUpperCase();
            const prefMatch = candidates.find((c) => c.iso === upperPref);
            if (prefMatch) {
                return prefMatch;
            }
        }
        return candidates.find((c) => c.preferredForDialCode) ?? candidates[0] ?? null;
    }

    return null;
}

function applyFormatGroups(digits: string, groups: readonly number[]): string {
    if (digits.length === 0 || groups.length === 0) {
        return digits;
    }
    const parts: string[] = [];
    let cursor = 0;
    for (const size of groups) {
        if (cursor >= digits.length) {
            break;
        }
        parts.push(digits.slice(cursor, cursor + size));
        cursor += size;
    }
    if (cursor < digits.length) {
        parts.push(digits.slice(cursor));
    }
    return parts.join(' ');
}

export function formatPhoneBuiltIn(
    raw: string,
    countryIso: string | null | undefined,
    displayFormat: 'international' | 'national' = 'international',
): string {
    const trimmed = raw.trim();
    if (trimmed === '') {
        return '';
    }
    const intl = normalizeInternationalPrefix(trimmed);
    if (intl.startsWith('+')) {
        const matched = detectCountryFromPlusInput(intl, countryIso);
        if (!matched) {
            return intl;
        }
        const nationalDigits = intl.slice(1 + matched.dialCode.length);
        if (nationalDigits.length === 0) {
            return `+${matched.dialCode}`;
        }
        if (displayFormat === 'national' && matched.iso === normalizeIsoCode(countryIso)) {
            const prefix = matched.trunkPrefix === '0' ? '0' : '';
            return `${prefix}${applyFormatGroups(nationalDigits, matched.formatGroups)}`;
        }
        return `+${matched.dialCode} ${applyFormatGroups(nationalDigits, matched.formatGroups)}`;
    }
    const meta = getCountryMetadata(countryIso);
    if (!meta) {
        return trimmed;
    }
    const digits = stripToDigits(trimmed);
    if (digits.length === 0) {
        return '';
    }
    const hasTrunk = meta.trunkPrefix !== '' && digits.startsWith(meta.trunkPrefix);
    const body = hasTrunk ? digits.slice(meta.trunkPrefix.length) : digits;
    const formatted = applyFormatGroups(body, meta.formatGroups);
    return hasTrunk ? `${meta.trunkPrefix}${formatted}` : formatted;
}

export interface BuiltInParseResult {
    e164: string | null;
    country: string | null;
    isPossible: boolean;
}

export function parsePhoneBuiltIn(
    raw: string,
    countryIso: string | null | undefined,
): BuiltInParseResult {
    const cleaned = extractPhoneExtension(raw).number.trim();
    if (cleaned === '') {
        return { e164: null, country: normalizeIsoCode(countryIso), isPossible: false };
    }

    const intl = normalizeInternationalPrefix(cleaned);
    if (intl.startsWith('+')) {
        const digits = intl.slice(1);
        const matched = detectCountryFromPlusInput(intl, countryIso);
        if (!matched) {
            const possible = digits.length >= 7 && digits.length <= 15;
            return { e164: possible ? `+${digits}` : null, country: null, isPossible: possible };
        }
        let national = digits.slice(matched.dialCode.length);
        if (
            matched.trunkPrefix !== '' &&
            national.startsWith(matched.trunkPrefix) &&
            national.length > matched.maxLength
        ) {
            national = national.slice(matched.trunkPrefix.length);
        }
        const total = matched.dialCode.length + national.length;
        const possible =
            national.length >= matched.minLength &&
            national.length <= matched.maxLength &&
            total <= 15;
        return {
            e164: `+${matched.dialCode}${national}`,
            country: matched.iso,
            isPossible: possible,
        };
    }

    const meta = getCountryMetadata(countryIso);
    const digits = stripToDigits(cleaned);
    if (!meta || digits.length === 0) {
        return { e164: null, country: normalizeIsoCode(countryIso), isPossible: false };
    }
    let national = digits;
    if (
        meta.trunkPrefix !== '' &&
        national.startsWith(meta.trunkPrefix) &&
        !(meta.trunkPrefix === '1' && national.length === meta.minLength)
    ) {
        national = national.slice(meta.trunkPrefix.length);
    }
    const total = meta.dialCode.length + national.length;
    const possible =
        national.length >= meta.minLength &&
        national.length <= meta.maxLength &&
        total <= 15;
    return {
        e164: `+${meta.dialCode}${national}`,
        country: meta.iso,
        isPossible: possible,
    };
}
