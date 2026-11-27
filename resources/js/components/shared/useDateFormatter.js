import { useCallback, useMemo } from 'react';
import { useCompanySettings } from './CompanySettingsProvider';
import { useLocale } from './LocaleProvider';
import { toArabicDigits } from '../../lib/translate';

// PHP-style date tokens rendered from explicit parts — honours the format
// string's ordering and separators exactly (unlike toLocaleDateString, which
// orders parts by the browser locale).
const MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const MONTHS_LONG = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const DAYS_SHORT = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const DAYS_LONG = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

const EN_NAMES = {
    monthsShort: MONTHS_SHORT,
    monthsLong: MONTHS_LONG,
    daysShort: DAYS_SHORT,
    daysLong: DAYS_LONG,
    amUpper: 'AM', pmUpper: 'PM', amLower: 'am', pmLower: 'pm',
};

// Localized month/weekday/AM-PM names per locale, built from Intl so the
// token renderer keeps the company date-format ordering while the names
// localize. `ar` is pinned to ar-EG-u-ca-gregory — a bare `ar`/`ar-SA`
// Intl would render Hijri month names (plan requires Gregorian).
const localeNamesCache = new Map();
export function localizedNames(locale) {
    if (!locale || locale === 'en') return EN_NAMES;
    const tag = locale === 'ar' ? 'ar-EG-u-ca-gregory' : locale;
    if (localeNamesCache.has(tag)) return localeNamesCache.get(tag);
    const monthShort = new Intl.DateTimeFormat(tag, { month: 'short' });
    const monthLong = new Intl.DateTimeFormat(tag, { month: 'long' });
    const dayShort = new Intl.DateTimeFormat(tag, { weekday: 'short' });
    const dayLong = new Intl.DateTimeFormat(tag, { weekday: 'long' });
    const periodFmt = new Intl.DateTimeFormat(tag, { hour: 'numeric', hour12: true });
    const dayPeriodOf = (h) =>
        (periodFmt.formatToParts(new Date(2000, 0, 1, h)).find((p) => p.type === 'dayPeriod') || {}).value || '';
    const am = dayPeriodOf(9);
    const pm = dayPeriodOf(21);
    const names = {
        monthsShort: Array.from({ length: 12 }, (_, m) => monthShort.format(new Date(2000, m, 15))),
        monthsLong: Array.from({ length: 12 }, (_, m) => monthLong.format(new Date(2000, m, 15))),
        // Jan 1 2023 was a Sunday — weekday index 0 = Sunday, matching getDay().
        daysShort: Array.from({ length: 7 }, (_, d) => dayShort.format(new Date(2023, 0, 1 + d))),
        daysLong: Array.from({ length: 7 }, (_, d) => dayLong.format(new Date(2023, 0, 1 + d))),
        amUpper: am, pmUpper: pm, amLower: am, pmLower: pm,
    };
    localeNamesCache.set(tag, names);
    return names;
}

const DATE_PREFIX_REGEX = /^(\d{4})-(\d{2})-(\d{2})/;

const pad2 = (n) => String(n).padStart(2, '0');

function renderTokens(format, parts, names = EN_NAMES) {
    let out = '';
    for (const ch of String(format || 'd/m/Y')) {
        switch (ch) {
            case 'Y': out += String(parts.year); break;
            case 'y': out += String(parts.year).slice(-2); break;
            case 'm': out += pad2(parts.month); break;
            case 'n': out += String(parts.month); break;
            case 'M': out += names.monthsShort[parts.month - 1] ?? ''; break;
            case 'F': out += names.monthsLong[parts.month - 1] ?? ''; break;
            case 'd': out += pad2(parts.day); break;
            case 'j': out += String(parts.day); break;
            case 'D': out += names.daysShort[parts.weekday] ?? ''; break;
            case 'l': out += names.daysLong[parts.weekday] ?? ''; break;
            case 'H': out += pad2(parts.hour24 ?? 0); break;
            case 'G': out += String(parts.hour24 ?? 0); break;
            case 'h': out += pad2(parts.hour12 ?? 12); break;
            case 'g': out += String(parts.hour12 ?? 12); break;
            case 'i': out += pad2(parts.minute ?? 0); break;
            case 's': out += pad2(parts.second ?? 0); break;
            case 'A': out += parts.dayPeriod === 'PM' ? names.pmUpper : names.amUpper; break;
            case 'a': out += parts.dayPeriod === 'PM' ? names.pmLower : names.amLower; break;
            default: out += ch;
        }
    }
    return out;
}

// Calendar parts from a date-only value's local calendar day — deliberately
// NOT timezone-shifted so 'Y-m-d' columns render the stored day as-is.
function localDateParts(date) {
    return {
        year: date.getFullYear(),
        month: date.getMonth() + 1,
        day: date.getDate(),
        weekday: date.getDay(),
    };
}

// Parts in the company's timezone — for true datetimes.
function zonedParts(date, timezone) {
    const parts = {};
    new Intl.DateTimeFormat('en-US', {
        timeZone: timezone,
        year: 'numeric', month: '2-digit', day: '2-digit', weekday: 'short',
        hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false,
    }).formatToParts(date).forEach((p) => {
        if (p.type !== 'literal') parts[p.type] = p.value;
    });
    const hour24 = Number(parts.hour === '24' ? 0 : parts.hour ?? 0);
    return {
        year: Number(parts.year),
        month: Number(parts.month),
        day: Number(parts.day),
        weekday: DAYS_SHORT.indexOf(parts.weekday),
        hour24,
        hour12: hour24 % 12 || 12,
        minute: Number(parts.minute ?? 0),
        second: Number(parts.second ?? 0),
        dayPeriod: hour24 < 12 ? 'AM' : 'PM',
    };
}

export function parseDateOnlyValue(val) {
    if (!val) return null;

    if (val instanceof Date) {
        if (isNaN(val.getTime())) return null;
        return new Date(val.getFullYear(), val.getMonth(), val.getDate(), 12, 0, 0, 0);
    }

    if (typeof val === 'string') {
        const match = val.match(DATE_PREFIX_REGEX);
        if (match) {
            const [, year, month, day] = match;
            return new Date(Number(year), Number(month) - 1, Number(day), 12, 0, 0, 0);
        }
    }

    const parsed = new Date(val);
    if (isNaN(parsed.getTime())) return null;

    return new Date(parsed.getFullYear(), parsed.getMonth(), parsed.getDate(), 12, 0, 0, 0);
}

export function formatDateValue(val, dateFormat = 'd/m/Y', { withWeekday = false, names = EN_NAMES, digitsFn = null } = {}) {
    const date = parseDateOnlyValue(val);
    if (!date) return '';

    const digits = digitsFn || ((s) => s);
    const rendered = digits(renderTokens(dateFormat, localDateParts(date), names));
    if (!withWeekday) return rendered;

    return renderTokens('l', localDateParts(date), names) + ', ' + rendered;
}

export function formatDateTimeValue(val, dateFormat = 'd/m/Y', timezone = 'UTC', { names = EN_NAMES, digitsFn = null } = {}) {
    if (!val) return '';
    const date = val instanceof Date ? val : new Date(val);
    if (isNaN(date.getTime())) return '';
    const digits = digitsFn || ((s) => s);

    try {
        return digits(renderTokens(`${dateFormat} H:i`, zonedParts(date, timezone), names));
    } catch {
        return digits(renderTokens(`${dateFormat} H:i`, {
            ...localDateParts(date),
            hour24: date.getHours(),
            hour12: date.getHours() % 12 || 12,
            minute: date.getMinutes(),
            second: date.getSeconds(),
            dayPeriod: date.getHours() < 12 ? 'AM' : 'PM',
        }, names));
    }
}

export function formatTimeValue(val, timezone = 'UTC', { names = EN_NAMES, digitsFn = null } = {}) {
    if (!val) return '';
    const date = val instanceof Date ? val : new Date(val);
    if (isNaN(date.getTime())) return '';
    const digits = digitsFn || ((s) => s);

    try {
        return digits(renderTokens('H:i', zonedParts(date, timezone), names));
    } catch {
        return digits(`${pad2(date.getHours())}:${pad2(date.getMinutes())}`);
    }
}

// Wall-clock `time` columns (meetings start_time/end_time, shift times) are
// stored without a date or timezone — they must render exactly as stored,
// never through a Date/tz conversion. There is no company `time_format`
// setting today; `H:i` is the system convention and this is the single seam
// for it (and for seconds-normalizing 'H:i:s' values).
export function formatWallTimeValue(val, timeFormat = 'H:i', { names = EN_NAMES, digitsFn = null } = {}) {
    if (!val && val !== 0) return '';

    let hour24, minute, second = 0;
    if (val instanceof Date) {
        if (isNaN(val.getTime())) return '';
        hour24 = val.getHours();
        minute = val.getMinutes();
        second = val.getSeconds();
    } else {
        const match = String(val).match(/(\d{1,2}):(\d{2})(?::(\d{2}))?/);
        if (!match) return String(val);
        hour24 = Number(match[1]);
        minute = Number(match[2]);
        second = Number(match[3] ?? 0);
    }

    const digits = digitsFn || ((s) => s);
    return digits(renderTokens(timeFormat, {
        hour24,
        hour12: hour24 % 12 || 12,
        minute,
        second,
        dayPeriod: hour24 < 12 ? 'AM' : 'PM',
    }, names));
}

export function formatDateInputValue(val = new Date(), timezone = 'UTC') {
    if (typeof val === 'string') {
        const match = val.match(DATE_PREFIX_REGEX);
        if (match) return match[0];
    }

    const date = val instanceof Date ? val : new Date(val);
    if (isNaN(date.getTime())) return '';

    try {
        return renderTokens('Y-m-d', zonedParts(date, timezone));
    } catch {
        return `${date.getFullYear()}-${pad2(date.getMonth() + 1)}-${pad2(date.getDate())}`;
    }
}

// Report/filter end-date convention: the LAST calendar day of the value's
// month (in the company timezone) — in-month future-dated documents (a
// payslip dated the 29th while today is the 27th) stay inside default
// report windows instead of being filtered out of view.
export function endOfMonthInputValue(val = new Date(), timezone = 'UTC') {
    const match = formatDateInputValue(val, timezone).match(DATE_PREFIX_REGEX);
    if (!match) return '';
    const year = Number(match[1]);
    const month = Number(match[2]);
    const lastDay = new Date(year, month, 0).getDate();
    return `${year}-${pad2(month)}-${pad2(lastDay)}`;
}

export function useDateFormatter() {
    const { dateFormat, timezone, timeFormat } = useCompanySettings();
    const { locale } = useLocale();
    const names = useMemo(() => localizedNames(locale), [locale]);
    // Arabic-Indic digits for display only — date-input values below stay
    // Latin because they feed machine formats (Y-m-d), not the user.
    const digitsFn = locale === 'ar' ? toArabicDigits : null;
    const fmtOpts = useMemo(() => ({ names, digitsFn }), [names, digitsFn]);

    const formatDateTime = useCallback(
        (val) => formatDateTimeValue(val, dateFormat, timezone, fmtOpts),
        [dateFormat, timezone, fmtOpts]
    );

    const formatDate = useCallback(
        (val) => formatDateValue(val, dateFormat, fmtOpts),
        [dateFormat, fmtOpts]
    );

    const formatDateWithDay = useCallback(
        (val) => formatDateValue(val, dateFormat, { withWeekday: true, ...fmtOpts }),
        [dateFormat, fmtOpts]
    );

    const formatTime = useCallback(
        (val) => formatTimeValue(val, timezone, fmtOpts),
        [timezone, fmtOpts]
    );

    const formatWallTime = useCallback(
        (val) => formatWallTimeValue(val, timeFormat, fmtOpts),
        [timeFormat, fmtOpts]
    );

    const toDateInputValue = useCallback(
        (val = new Date()) => formatDateInputValue(val, timezone),
        [timezone]
    );

    const toEndOfMonthInputValue = useCallback(
        (val = new Date()) => endOfMonthInputValue(val, timezone),
        [timezone]
    );

    // "November 2026" → localized month + year (dashboard trend captions).
    // Parses server 'F Y' strings and ISO dates alike.
    const formatMonthYear = useCallback(
        (val) => formatDateValue(val, 'F Y', fmtOpts),
        [fmtOpts]
    );

    return { formatDateTime, formatDate, formatDateWithDay, formatTime, formatWallTime, formatMonthYear, toDateInputValue, toEndOfMonthInputValue, names, digitsFn };
}

export default useDateFormatter;
