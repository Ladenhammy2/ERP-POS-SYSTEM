import React from 'react';
import { useT } from '../../../../components/shared';

const categoryConfig = {
    identity: { label: t('Identity'), color: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400' },
    employment: { label: t('Employment'), color: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    education: { label: t('Education'), color: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400' },
    tax: { label: t('Tax'), color: 'bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-400' },
    payroll: { label: t('Payroll'), color: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    compliance: { label: t('Compliance'), color: 'bg-teal-100 text-teal-700 dark:bg-teal-900/30 dark:text-teal-400' },
    medical: { label: t('Medical'), color: 'bg-pink-100 text-pink-700 dark:bg-pink-900/30 dark:text-pink-400' },
    performance: { label: t('Performance'), color: 'bg-cyan-100 text-cyan-700 dark:bg-cyan-900/30 dark:text-cyan-400' },
    disciplinary: { label: t('Disciplinary'), color: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    training: { label: t('Training'), color: 'bg-yellow-100 text-yellow-700 dark:bg-yellow-900/30 dark:text-yellow-400' },
    other: { label: t('Other'), color: 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400' },
};

export default function DocumentTypeBadge({ category }) {
    const t = useT();
    const cfg = categoryConfig[category] || categoryConfig.other;
    return (
        <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ${cfg.color}`}>
            {t(cfg.label)}
        </span>
    );
}
