import React from 'react';
import { useT } from '../../../../components/shared';

const statusConfig = {
    pending_review: { label: t('Pending Review'), color: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    approved: { label: t('Approved'), color: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    rejected: { label: t('Rejected'), color: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    changes_requested: { label: t('Changes Requested'), color: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    expired: { label: t('Expired'), color: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    superseded: { label: t('Superseded'), color: 'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400' },
    withdrawn: { label: t('Withdrawn'), color: 'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400' },
    archived: { label: t('Archived'), color: 'bg-violet-100 text-violet-700 dark:bg-violet-900/30 dark:text-violet-400' },
};

export function StatusBadge({ status }) {
    const t = useT();
    const cfg = statusConfig[status] || { label: status, color: 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400' };
    return (
        <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ${cfg.color}`}>
            {t(cfg.label)}
        </span>
    );
}

export function ExpiryBadge({ daysUntilExpiry, status }) {
    const t = useT();
    if (daysUntilExpiry === null || daysUntilExpiry === undefined) return null;
    if (status !== 'approved') return null;

    if (daysUntilExpiry < 0) {
        return <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400">{t('Expired')}</span>;
    }
    if (daysUntilExpiry <= 7) {
        return <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400">{t('{d}d left', { d: daysUntilExpiry })}</span>;
    }
    if (daysUntilExpiry <= 30) {
        return <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-400">{t('{d}d left', { d: daysUntilExpiry })}</span>;
    }
    if (daysUntilExpiry <= 90) {
        return <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-yellow-100 text-yellow-700 dark:bg-yellow-900/30 dark:text-yellow-400">{t('{d}d left', { d: daysUntilExpiry })}</span>;
    }
    return <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400">{t('{d}d left', { d: daysUntilExpiry })}</span>;
}

export default StatusBadge;
