import React from 'react';
import { Construction } from 'lucide-react';
import { useT } from '../../../../components/shared';

/**
 * Generic "coming soon" placeholder for report tabs that haven't been
 * built out yet. Keeps the tab navigable and visually consistent with
 * the rest of the POS Reports section while the real report is developed.
 */
export default function ReportPlaceholderPage({ title, description, icon: Icon = Construction }) {
    const t = useT();
    return (
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-12"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl -mt-12 -mx-12 mb-4" />
            <div className="flex flex-col items-center justify-center text-center max-w-md mx-auto">
                <div className="w-16 h-16 rounded-full bg-indigo-100 dark:bg-indigo-900/30 flex items-center justify-center mb-4">
                    <Icon className="w-8 h-8 text-indigo-600 dark:text-indigo-400" />
                </div>
                <h3 className="text-lg font-semibold text-gray-800 dark:text-white mb-2">{t(title)}</h3>
                <p className="text-sm text-slate-500 dark:text-slate-400">{description ? t(description) : null}</p>
                <span className="mt-4 inline-flex items-center px-3 py-1 rounded-full text-xs font-medium bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400">
                    {t('Coming Soon')}
                </span>
            </div>
        </div>
    );
}
