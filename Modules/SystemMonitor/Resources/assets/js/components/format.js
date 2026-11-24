/** "12s ago" / "4m ago" / "2h ago" from a seconds count. Pass `t` for localized output. */
export function timeAgo(seconds, t) {
    if (seconds === null || seconds === undefined) return '—';
    if (!t) t = (s) => s;
    if (seconds < 5) return t('just now');
    if (seconds < 60) return t('{n}s ago', { n: Math.floor(seconds) });
    if (seconds < 3600) return t('{n}m ago', { n: Math.floor(seconds / 60) });
    if (seconds < 86400) return t('{n}h ago', { n: Math.floor(seconds / 3600) });
    return t('{n}d ago', { n: Math.floor(seconds / 86400) });
}

export function formatMb(mb) {
    if (mb === null || mb === undefined) return '—';
    return mb >= 1024 ? `${(mb / 1024).toFixed(1)} GB` : `${Math.round(mb)} MB`;
}
