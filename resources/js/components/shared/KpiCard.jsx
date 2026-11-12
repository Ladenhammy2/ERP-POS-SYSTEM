import React, { useLayoutEffect, useRef } from 'react';
import { TrendingUp, TrendingDown } from 'lucide-react';

// Uniform neutral chip for every card icon — per-card pastel colors read
// as decorative noise; one muted treatment keeps the dashboard professional.
const chipClass = 'bg-slate-100 dark:bg-slate-800 text-slate-500 dark:text-slate-400';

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

/**
 * Shrinks an element's font until its single-line text fits its width.
 * Starts from the element's computed size (so Tailwind breakpoints still
 * set the ceiling) and floors at `min` px.
 */
function useFitFont(min = 9, deps = []) {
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

export default function KpiCard({
    title,
    value,
    subtitle = '',
    icon: Icon,
    trend = null,
    trendLabel = '',
    color = 'indigo',
    loading = false,
    tooltip = null,
}) {
    const valueRef = useFitFont(9, [value]);
    const bar = BAR_COLORS[color] || BAR_COLORS.indigo;

    if (loading) {
        return (
            <div className="relative overflow-hidden bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 sm:p-5 animate-pulse">
                <div aria-hidden="true" className={`absolute left-0 top-0 bottom-0 w-1 ${bar}`} />
                <div className="h-4 bg-gray-200 dark:bg-slate-700 rounded w-1/3 mb-3" />
                <div className="h-8 bg-gray-200 dark:bg-slate-700 rounded w-1/2 mb-2" />
                <div className="h-3 bg-gray-200 dark:bg-slate-700 rounded w-1/4" />
            </div>
        );
    }

    return (
        <div title={tooltip || undefined} className="relative overflow-hidden bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 sm:p-5 hover:shadow-md transition-shadow">
            <div aria-hidden="true" className={`absolute left-0 top-0 bottom-0 w-1 ${bar}`} />
            {/* Top row: heading + icon. The value below gets the full card
                width so the auto-fit font stays as large as possible. */}
            <div className="flex items-start justify-between gap-2">
                <p className="text-xs sm:text-sm text-gray-500 dark:text-slate-400 font-medium break-words min-w-0">{title}</p>
                {Icon && (
                    <div className={`w-7 h-7 sm:w-10 sm:h-10 rounded-lg flex items-center justify-center flex-shrink-0 ${chipClass}`}>
                        <Icon className="w-4 h-4 sm:w-5 sm:h-5" />
                    </div>
                )}
            </div>
            <div ref={valueRef} className="text-lg sm:text-2xl font-bold text-gray-800 dark:text-white mt-1.5 whitespace-nowrap leading-tight">{value}</div>
            {subtitle && (
                <p className="text-xs text-gray-400 dark:text-slate-500 mt-0.5">{subtitle}</p>
            )}
            {trend !== null && (
                <div className="flex items-center gap-1 mt-2">
                    {trend >= 0 ? (
                        <TrendingUp className="w-4 h-4 text-green-500" />
                    ) : (
                        <TrendingDown className="w-4 h-4 text-red-500" />
                    )}
                    <span className={`text-xs font-medium ${trend >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>
                        {trend >= 0 ? '+' : ''}{trend}%
                    </span>
                    {trendLabel && (
                        <span className="text-xs text-gray-400 dark:text-slate-500">{trendLabel}</span>
                    )}
                </div>
            )}
        </div>
    );
}
