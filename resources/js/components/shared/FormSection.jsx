import React from 'react';
import { useT } from './LocaleProvider';

export default function FormSection({ title, icon: Icon, columns = 2, children, className = '', bodyClassName = '', actions = null }) {
    const t = useT();
    const gridCols = columns === 1
        ? 'grid-cols-1'
        : columns === 2
        ? 'grid-cols-2'
        : columns === 3
        ? 'grid-cols-2 lg:grid-cols-3'
        : columns === 4
        ? 'grid-cols-2 sm:grid-cols-2 lg:grid-cols-4'
        : 'grid-cols-2';

    return (
        <fieldset className={`border border-slate-300 dark:border-slate-700 rounded-lg p-2.5 sm:p-4 bg-slate-50/50 dark:bg-slate-800/30 ${className}`}>
            {title && (
                <legend className="px-1.5 sm:px-2 text-[11px] sm:text-sm font-semibold text-indigo-600 dark:text-indigo-400 flex items-center gap-1 sm:gap-1.5">
                    {Icon && <Icon className="w-3.5 h-3.5 sm:w-4 sm:h-4" />}
                    {typeof title === 'string' ? t(title) : title}
                    {actions && (
                        <span className="ms-2 flex items-center gap-1">
                            {actions}
                        </span>
                    )}
                </legend>
            )}
            {/* An only child always spans the full section width — a lone
                block (textarea, summary list, payment panel) must not be
                squeezed into the first grid column. */}
            <div className={`grid ${gridCols} gap-2.5 sm:gap-4 [&>*:only-child]:col-span-full ${bodyClassName}`}>
                {children}
            </div>
        </fieldset>
    );
}
