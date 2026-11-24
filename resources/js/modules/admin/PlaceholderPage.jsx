import React from 'react';
import { Package } from 'lucide-react';
import { useT } from '../../components/shared';

export default function PlaceholderPage({ icon: Icon = Package, title = 'Coming soon', description = 'This section is under construction.' }) {
    const t = useT();
    return (
        <div className="flex flex-col items-center justify-center py-24 text-center">
            <div className="w-16 h-16 rounded-2xl bg-slate-50 dark:bg-slate-800 flex items-center justify-center mb-4">
                <Icon className="h-8 w-8 text-slate-300 dark:text-slate-600" />
            </div>
            <h2 className="text-lg font-semibold text-slate-700 dark:text-slate-200 mb-1">{t(title)}</h2>
            <p className="text-sm text-slate-500 dark:text-slate-400 max-w-md">{t(description)}</p>
        </div>
    );
}
