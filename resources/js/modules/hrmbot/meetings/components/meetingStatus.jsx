import React from 'react';
import { useT } from '../../../../components/shared';

export const statusConfig = {
    scheduled: {
        label: t('Scheduled'),
        badgeClass: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',
        dotClass: 'bg-blue-500',
    },
    completed: {
        label: t('Completed'),
        badgeClass: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
        dotClass: 'bg-green-500',
    },
    cancelled: {
        label: t('Cancelled'),
        badgeClass: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
        dotClass: 'bg-red-500',
    },
    postponed: {
        label: t('Postponed'),
        badgeClass: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
        dotClass: 'bg-amber-500',
    },
};

export const typeConfig = {
    physical: { label: t('Physical'), icon: '📍' },
    virtual: { label: t('Virtual'), icon: '💻' },
    hybrid: { label: t('Hybrid'), icon: '🔀' },
};

export function StatusBadge({ status }) {
    const t = useT();
    const config = statusConfig[status] || { label: status, badgeClass: 'bg-gray-100 text-gray-700 dark:bg-slate-700 dark:text-slate-300' };
    return (
        <span className={`inline-flex items-center gap-1.5 px-2.5 py-1 text-xs font-medium rounded-full ${config.badgeClass}`}>
            <span className={`w-1.5 h-1.5 rounded-full ${config.dotClass || 'bg-gray-400'}`} />
            {t(config.label)}
        </span>
    );
}

export function TypeBadge({ type }) {
    const t = useT();
    const config = typeConfig[type] || { label: type, icon: '📋' };
    return (
        <span className="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium rounded-md bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-slate-300">
            <span>{config.icon}</span>
            {t(config.label)}
        </span>
    );
}
