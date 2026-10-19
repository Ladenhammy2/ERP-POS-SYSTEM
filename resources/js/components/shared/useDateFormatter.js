import { useCallback } from 'react';
import { useCompanySettings } from './CompanySettingsProvider';

// PHP-style date tokens rendered from explicit parts — honours the format
// string's ordering and separators exactly (unlike toLocaleDateString, which
// orders parts by the browser locale).
const MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const MONTHS_LONG = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const DAYS_SHORT = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const DAYS_LONG = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

const DATE_PREFIX_REGEX = /^(\d{4})-(\d{2})-(\d{2})/;

const pad2 = (n) => String(n).padStart(2, '0');

function renderTokens(format, parts) {
    let out = '';
    for (const ch of String(format || 'd/m/Y')) {
        switch (ch) {
            case 'Y': out += String(parts.year); break;
            case 'y': out += String(parts.year).slice(-2); break;
            case 'm': out += pad2(parts.month); break;
            case 'n': out += String(parts.month); break;
            case 'M': out += MONTHS_SHORT[parts.month - 1] ?? ''; break;
            case 'F': out += MONTHS_LONG[parts.month - 1] ?? ''; break;
            case 'd': out += pad2(parts.day); break;
            case 'j': out += String(parts.day); break;
            case 'D': out += DAYS_SHORT[parts.weekday] ?? ''; break;
            case 'l': out += DAYS_LONG[parts.weekday] ?? ''; break;
            case 'H': out += pad2(parts.hour24 ?? 0); break;
            case 'G': out += String(parts.hour24 ?? 0); break;
            case 'h': out += pad2(parts.hour12 ?? 12); break;
            case 'g': out += String(parts.hour12 ?? 12); break;
            case 'i': out += pad2(parts.minute ?? 0); break;
            case 's': out += pad2(parts.second ?? 0); break;
            case 'A': out += (parts.dayPeriod ?? '').toUpperCase(); break;
            case 'a': out += (parts.dayPeriod ?? '').toLowerCase(); break;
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

export function formatDateValue(val, dateFormat = 'd/m/Y', { withWeekday = false } = {}) {
    const date = parseDateOnlyValue(val);
    if (!date) return '';

    const rendered = renderTokens(dateFormat, localDateParts(date));
    if (!withWeekday) return rendered;

    return renderTokens('l', localDateParts(date)) + ', ' + rendered;
}

export function formatDateTimeValue(val, dateFormat = 'd/m/Y', timezone = 'UTC') {
    if (!val) return '';
    const date = val instanceof Date ? val : new Date(val);
    if (isNaN(date.getTime())) return '';

    try {
        return renderTokens(`${dateFormat} H:i`, zonedParts(date, timezone));
    } catch {
        return renderTokens(`${dateFormat} H:i`, {
            ...localDateParts(date),
            hour24: date.getHours(),
            hour12: date.getHours() % 12 || 12,
            minute: date.getMinutes(),
            second: date.getSeconds(),
            dayPeriod: date.getHours() < 12 ? 'AM' : 'PM',
        });
    }
}

export function formatTimeValue(val, timezone = 'UTC') {
    if (!val) return '';
    const date = val instanceof Date ? val : new Date(val);
    if (isNaN(date.getTime())) return '';

    try {
        return renderTokens('H:i', zonedParts(date, timezone));
    } catch {
        return `${pad2(date.getHours())}:${pad2(date.getMinutes())}`;
    }
}

// Wall-clock `time` columns (meetings start_time/end_time, shift times) are
// stored without a date or timezone — they must render exactly as stored,
// never through a Date/tz conversion. There is no company `time_format`
// setting today; `H:i` is the system convention and this is the single seam
// for it (and for seconds-normalizing 'H:i:s' values).
export function formatWallTimeValue(val, timeFormat = 'H:i') {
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

    return renderTokens(timeFormat, {
        hour24,
        hour12: hour24 % 12 || 12,
        minute,
        second,
        dayPeriod: hour24 < 12 ? 'AM' : 'PM',
    });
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

export function useDateFormatter() {
    const { dateFormat, timezone, timeFormat } = useCompanySettings();

    const formatDateTime = useCallback(
        (val) => formatDateTimeValue(val, dateFormat, timezone),
        [dateFormat, timezone]
    );

    const formatDate = useCallback(
        (val) => formatDateValue(val, dateFormat),
        [dateFormat]
    );

    const formatDateWithDay = useCallback(
        (val) => formatDateValue(val, dateFormat, { withWeekday: true }),
        [dateFormat]
    );

    const formatTime = useCallback(
        (val) => formatTimeValue(val, timezone),
        [timezone]
    );

    const formatWallTime = useCallback(
        (val) => formatWallTimeValue(val, timeFormat),
        [timeFormat]
    );

    const toDateInputValue = useCallback(
        (val = new Date()) => formatDateInputValue(val, timezone),
        [timezone]
    );

    return { formatDateTime, formatDate, formatDateWithDay, formatTime, formatWallTime, toDateInputValue };
}

export default useDateFormatter;
