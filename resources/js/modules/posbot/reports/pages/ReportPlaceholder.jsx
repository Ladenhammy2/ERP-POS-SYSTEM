import React from 'react';
import { Construction } from 'lucide-react';
import { useT } from '../../../../components/shared';

export default function ReportPlaceholder({ title, description, icon: Icon = Construction }) {
    const t = useT();
    return (
        <div className="flex flex-col items-center justify-center py-20 px-4 text-center">
            <div className="w-16 h-16 rounded-2xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center mb-4">
                <Icon className="w-8 h-8 text-slate-400 dark:text-slate-500" />
            </div>
            <h3 className="text-lg font-semibold text-slate-700 dark:text-slate-200 mb-1">{t(title)}</h3>
            <p className="text-sm text-slate-400 dark:text-slate-500 max-w-md">
                {description ? t(description) : t('This report is under construction and will be available soon.')}
            </p>
        </div>
    );
}
