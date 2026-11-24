import React from 'react';
import { useT } from '../../../components/shared';

export default function StockTransferPage() {
    const t = useT();
    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Stock Transfer')}</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Transfer stock between locations.')}</p>
            </div>
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-12 text-center">
                <p className="text-gray-400 dark:text-slate-500 text-sm">{t('Stock transfer management coming soon.')}</p>
            </div>
        </div>
    );
}
