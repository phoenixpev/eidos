const TOKEN_PATTERNS: Record<string, RegExp> = {
    '#': /\d/,
    '9': /\d/,
    A: /[A-Za-z]/,
    '*': /[A-Za-z0-9]/,
};

function isTokenChar(ch: string): boolean {
    return Object.prototype.hasOwnProperty.call(TOKEN_PATTERNS, ch);
}

/**
 * Applies an input mask to `value`.
 * Tokens: `#`/`9` digit, `A` letter, `*` alphanumeric.
 * All other characters in `mask` are treated as literal separators.
 */
export function applyMask(value: string, mask: string | null | undefined): string {
    if (!mask) {
        return value;
    }

    let result = '';
    let valueIndex = 0;

    for (let maskIndex = 0; maskIndex < mask.length && valueIndex < value.length; maskIndex += 1) {
        const maskChar = mask[maskIndex];
        if (maskChar === undefined) {
            break;
        }

        if (isTokenChar(maskChar)) {
            const pattern = TOKEN_PATTERNS[maskChar];
            if (!pattern) {
                continue;
            }
            while (valueIndex < value.length) {
                const candidate = value[valueIndex];
                valueIndex += 1;
                if (candidate !== undefined && pattern.test(candidate)) {
                    result += candidate;
                    break;
                }
            }
        } else {
            result += maskChar;
            if (value[valueIndex] === maskChar) {
                valueIndex += 1;
            }
        }
    }

    return result;
}

/**
 * Strips literal mask characters and returns only characters matching mask tokens.
 */
export function unmaskValue(value: string, mask: string | null | undefined): string {
    if (!mask) {
        return value;
    }

    let result = '';
    let valueIndex = 0;

    for (let maskIndex = 0; maskIndex < mask.length && valueIndex < value.length; maskIndex += 1) {
        const maskChar = mask[maskIndex];
        if (maskChar === undefined) {
            break;
        }

        if (isTokenChar(maskChar)) {
            const pattern = TOKEN_PATTERNS[maskChar];
            if (!pattern) {
                continue;
            }
            while (valueIndex < value.length) {
                const candidate = value[valueIndex];
                valueIndex += 1;
                if (candidate !== undefined && pattern.test(candidate)) {
                    result += candidate;
                    break;
                }
            }
        } else if (value[valueIndex] === maskChar) {
            valueIndex += 1;
        }
    }

    return result;
}
