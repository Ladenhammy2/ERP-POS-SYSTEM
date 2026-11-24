/**
 * Core translation store — English-as-key, identity by default.
 *
 * The Localization module is what fills `dictionary`/`locale` via
 * LocaleProvider; with the module absent or disabled both stay empty
 * and every translate() call returns its input unchanged, so call
 * sites are safe unconditionally.
 */

let dictionary = {};
let currentLocale = 'en';
const listeners = new Set();

const AR_DIGITS = '٠١٢٣٤٥٦٧٨٩';
const EASTERN = /[\u0660-\u0669]/;

/** Latin digits → Arabic-Indic inside a finished string. */
export function toArabicDigits(text) {
    return String(text).replace(/[0-9]/g, (d) => AR_DIGITS[Number(d)]);
}

/** The reverse — used where an Arabic-formatted number is reparsed. */
export function toLatinDigits(text) {
    return String(text).replace(/[٠-٩]/g, (d) => String(AR_DIGITS.indexOf(d)));
}

/**
 * Look up `text` in the active dictionary, substitute {name} vars,
 * convert digits when the locale is Arabic-Indic (ar — opt out with
 * { digits: false } for strings that must keep Latin numbers).
 */
export function translate(text, vars = null, { digits = true } = {}) {
    // Nullish input renders nothing — under `ar` the digit pass would
    // otherwise stringify it into a visible "undefined"/"null".
    if (text == null) return '';

    let out = String(dictionary[text] ?? text);

    if (vars) {
        for (const [name, value] of Object.entries(vars)) {
            out = out.split(`{${name}}`).join(String(value));
        }
    }

    if (digits && currentLocale === 'ar') {
        out = toArabicDigits(out);
    }

    return out;
}

/** Short alias matching the PHP __() convention. */
export const t = translate;

/** Called by LocaleProvider when a dictionary finishes loading. */
export function setDictionary(locale, strings) {
    currentLocale = locale || 'en';
    dictionary = strings && typeof strings === 'object' ? strings : {};
    listeners.forEach((fn) => fn());
}

export function getLocale() {
    return currentLocale;
}

/** Subscribe to dictionary changes (LocaleProvider wires re-render). */
export function onDictionaryChange(fn) {
    listeners.add(fn);
    return () => listeners.delete(fn);
}

/** True when the active locale's strings include an Eastern digit already. */
export function hasEasternDigits(text) {
    return EASTERN.test(String(text));
}
