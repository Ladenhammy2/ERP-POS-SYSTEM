import React from 'react';
import { Megaphone } from 'lucide-react';
import { useT } from '../../../../components/shared';

export default function MarketingTeamPage() {
    const t = useT();
    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <Megaphone className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Marketing Team Sample Management')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage marketing team samples.')}</p>
                </div>
            </div>
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-12 text-center">
                <Megaphone className="w-12 h-12 mx-auto text-gray-300 dark:text-slate-700 mb-3" />
                <p className="text-gray-500 dark:text-slate-400">{t('This module is under construction.')}</p>
            </div>
        </div>
    );
}
