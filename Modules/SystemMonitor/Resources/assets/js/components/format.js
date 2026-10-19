/** "12s ago" / "4m ago" / "2h ago" from a seconds count. */
export function timeAgo(seconds) {
    if (seconds === null || seconds === undefined) return '—';
    if (seconds < 5) return 'just now';
    if (seconds < 60) return `${Math.floor(seconds)}s ago`;
    if (seconds < 3600) return `${Math.floor(seconds / 60)}m ago`;
    if (seconds < 86400) return `${Math.floor(seconds / 3600)}h ago`;
    return `${Math.floor(seconds / 86400)}d ago`;
}

export function formatMb(mb) {
    if (mb === null || mb === undefined) return '—';
    return mb >= 1024 ? `${(mb / 1024).toFixed(1)} GB` : `${Math.round(mb)} MB`;
}
