import React, { useLayoutEffect, useRef } from 'react';
import { TrendingUp, TrendingDown, ArrowRight } from 'lucide-react';

// Semantic left accent bar — full class names so Tailwind's JIT keeps them.
const BAR_COLORS = {
    indigo: 'bg-indigo-500',
    green: 'bg-emerald-500',
    blue: 'bg-blue-500',
    purple: 'bg-purple-500',
    red: 'bg-red-500',
    amber: 'bg-amber-500',
    teal: 'bg-teal-500',
    slate: 'bg-slate-400',
    cyan: 'bg-cyan-500',
    orange: 'bg-orange-500',
};

// Semantic pastel circle per card color — the icon carries the card's
// meaning alongside the accent bar. One tint level (100 / 500-15%)
// keeps the row uniform; full class names so Tailwind's JIT keeps them.
const ICON_COLORS = {
    indigo: 'bg-indigo-100 dark:bg-indigo-500/15 text-indigo-600 dark:text-indigo-400',
    green: 'bg-emerald-100 dark:bg-emerald-500/15 text-emerald-600 dark:text-emerald-400',
    blue: 'bg-blue-100 dark:bg-blue-500/15 text-blue-600 dark:text-blue-400',
    purple: 'bg-purple-100 dark:bg-purple-500/15 text-purple-600 dark:text-purple-400',
    red: 'bg-red-100 dark:bg-red-500/15 text-red-600 dark:text-red-400',
    amber: 'bg-amber-100 dark:bg-amber-500/15 text-amber-600 dark:text-amber-400',
    teal: 'bg-teal-100 dark:bg-teal-500/15 text-teal-600 dark:text-teal-400',
    slate: 'bg-slate-100 dark:bg-slate-500/15 text-slate-500 dark:text-slate-400',
    cyan: 'bg-cyan-100 dark:bg-cyan-500/15 text-cyan-600 dark:text-cyan-400',
    orange: 'bg-orange-100 dark:bg-orange-500/15 text-orange-600 dark:text-orange-400',
};

// Delta colors by business meaning — `goodWhenDown` flips good/bad for
// metrics where rising is bad (returns, credit, expenses); the glyph
// keeps its direction, only the color inverts. Flat (0%) stays neutral.
const DELTA_TONES = {
    good: 'text-emerald-600 dark:text-emerald-400',
    bad: 'text-red-600 dark:text-red-400',
    flat: 'text-slate-400 dark:text-slate-500',
};

/**
 * Shrinks an element's font until its single-line text fits its width.
 * Starts from the element's computed size (so Tailwind breakpoints still
 * set the ceiling) and floors at `min` px. Exported — the POS summary
 * tiles reuse it for the same "never clip a money value" guarantee.
 */
export function useFitFont(min = 9, deps = []) {
    const ref = useRef(null);

    useLayoutEffect(() => {
        const el = ref.current;
        if (!el) return;

        const fit = () => {
            el.style.fontSize = '';
            let size = parseFloat(getComputedStyle(el).fontSize);
            while (size > min && el.scrollWidth > el.clientWidth) {
                size -= 0.5;
                el.style.fontSize = `${size}px`;
            }
        };

        fit();
        const ro = new ResizeObserver(fit);
        ro.observe(el);
        return () => ro.disconnect();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [min, ...deps]);

    return ref;
}

/**
 * Splits a formatted money string into its currency code and bare amount
 * so the code can render as its own small inline unit (and wrap above the
 * digits under very large text instead of clipping). Handles both symbol
 * positions ("USD 1,234.00" and "1,234.00 USD"). Non-currency values
 * ("12 orders", "—") pass through with currency null.
 */
export function splitCurrencyValue(value) {
    if (typeof value !== 'string') return { currency: null, amount: value };
    const before = value.match(/^([A-Z]{3})\s+(.+)$/);
    if (before) return { currency: before[1], amount: before[2] };
    const after = value.match(/^(.+?)\s+([A-Z]{3})$/);
    if (after) return { currency: after[2], amount: after[1] };
    return { currency: null, amount: value };
}

export default function KpiCard({
    title,
    value,
    subtitle = '',
    icon: Icon,
    trend = null,
    trendLabel = '',
    goodWhenDown = false,
    color = 'indigo',
    loading = false,
    tooltip = null,
}) {
    const valueRef = useFitFont(9, [value]);
    const bar = BAR_COLORS[color] || BAR_COLORS.indigo;
    const chip = ICON_COLORS[color] || ICON_COLORS.indigo;
    const meta = [subtitle, trendLabel].filter(Boolean).join(' · ');

    if (loading) {
        return (
            <div className="relative overflow-hidden bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-3 sm:p-4 animate-pulse">
                <div aria-hidden="true" className={`absolute left-0 top-0 bottom-0 w-1 ${bar}`} />
                <div className="flex items-center gap-3">
                    <div className="w-11 h-11 rounded-full bg-gray-200 dark:bg-slate-700 flex-shrink-0" />
                    <div className="min-w-0 flex-1">
                        <div className="h-3 bg-gray-200 dark:bg-slate-700 rounded w-2/3 mb-2" />
                        <div className="h-6 bg-gray-200 dark:bg-slate-700 rounded w-1/2 mb-1.5" />
                        <div className="h-2.5 bg-gray-200 dark:bg-slate-700 rounded w-2/5" />
                    </div>
                </div>
            </div>
        );
    }

    const hasTrend = trend !== null && trend !== undefined;
    const delta = !hasTrend
        ? null
        : trend === 0
            ? DELTA_TONES.flat
            : (trend > 0) !== goodWhenDown ? DELTA_TONES.good : DELTA_TONES.bad;
    // Whole numbers once the magnitude is large — "+240%" reads cleaner
    // than "+239.6%"; decimals only help near zero.
    const trendDisplay = hasTrend && Math.abs(trend) >= 100 ? Math.round(trend) : trend;
    const { currency, amount } = splitCurrencyValue(value);

    return (
        <div title={tooltip || undefined} className="relative overflow-hidden bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-3 sm:p-4 hover:shadow-md transition-shadow">
            <div aria-hidden="true" className={`absolute left-0 top-0 bottom-0 w-1 ${bar}`} />
            {/* Icon left, text claims the rest of the full-width row —
                one card per row on phones (.kpi-grid is 1fr below sm). */}
            <div className="flex items-center gap-3">
                {Icon && (
                    <div className={`w-11 h-11 rounded-full flex items-center justify-center flex-shrink-0 ${chip}`}>
                        <Icon className="w-5 h-5" />
                    </div>
                )}
                <div className="min-w-0 flex-1">
                    {/* Titles wrap instead of truncating; break-words covers an
                        unbreakable word and line-clamp-2 + tooltip is the guard. */}
                    <p
                        title={typeof title === 'string' ? title : undefined}
                        className="text-xs uppercase tracking-wider font-medium text-gray-500 dark:text-slate-400 leading-snug line-clamp-2 break-words"
                    >{title}</p>
                    {/* Currency sits inline before the value; on very large
                        text flex-wrap drops the value under it ("currency wraps
                        above the number") instead of clipping. min-w-0 lets the
                        value flex item shrink below the nowrap text width —
                        without it clientWidth always equals scrollWidth and
                        useFitFont can never engage; truncate is only the
                        >9px-floor fallback. */}
                    <div className="flex flex-wrap items-baseline gap-x-2 gap-y-0.5 mt-0.5">
                        {currency && (
                            <span className="text-sm font-semibold uppercase text-gray-400 dark:text-slate-500 flex-shrink-0">{currency}</span>
                        )}
                        <div
                            ref={valueRef}
                            title={typeof value === 'string' ? value : undefined}
                            className="min-w-0 truncate whitespace-nowrap leading-tight tabular-nums font-bold text-gray-800 dark:text-white text-[22px]"
                        >
                            {amount}
                        </div>
                        {delta && (
                            <span className={`inline-flex items-center gap-0.5 text-xs font-semibold flex-shrink-0 ${delta}`}>
                                {trend === 0 ? (
                                    <ArrowRight className="w-3.5 h-3.5" aria-hidden="true" />
                                ) : trend > 0 ? (
                                    <TrendingUp className="w-3.5 h-3.5" aria-hidden="true" />
                                ) : (
                                    <TrendingDown className="w-3.5 h-3.5" aria-hidden="true" />
                                )}
                                {trend > 0 ? '+' : ''}{trendDisplay}%
                            </span>
                        )}
                    </div>
                    {meta && (
                        <p title={meta} className="text-[11px] text-gray-400 dark:text-slate-500 leading-snug line-clamp-2 break-words mt-1">{meta}</p>
                    )}
                </div>
            </div>
        </div>
    );
}
