import React from 'react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useT } from './LocaleProvider';

const defaultPageSizeOptions = [5, 10, 15, 25, 50, 100, 500, 'All'];

function clampPage(page, total) {
    return Math.max(1, Math.min(page, total || 1));
}

function getPageNumbers(total, current, max = 7) {
    if (total <= max) return Array.from({ length: total }, (_, i) => i + 1);

    let start = current - Math.floor(max / 2);
    let end = current + Math.floor(max / 2);

    if (start < 1) {
        start = 1;
        end = start + max - 1;
    }
    if (end > total) {
        end = total;
        start = end - max + 1;
    }

    const pages = [];
    for (let i = start; i <= end; i += 1) pages.push(i);
    return pages;
}

export default function Pagination({
    currentPage = 1,
    onPageChange,
    pageSize = 10,
    onPageSizeChange,
    totalItems = 0,
    pageSizeOptions = defaultPageSizeOptions,
    showPageSize = true,
    className = '',
}) {
    const t = useT();
    const effectivePageSize = pageSize === 'All' ? Infinity : Number(pageSize);
    const totalPages = effectivePageSize === Infinity ? 1 : Math.ceil(totalItems / effectivePageSize);
    const start = totalItems === 0 ? 0 : (effectivePageSize === Infinity ? 1 : (currentPage - 1) * effectivePageSize + 1);
    const end = effectivePageSize === Infinity ? totalItems : Math.min(currentPage * effectivePageSize, totalItems);

    const pages = getPageNumbers(totalPages, currentPage);

    return (
        <div className={`flex flex-wrap items-center justify-between gap-3 px-4 py-3 border-t border-gray-100 dark:border-slate-800 ${className}`}>
            <div className="text-xs sm:text-sm text-gray-500 dark:text-slate-400">
                {showPageSize ? (
                    <div className="flex items-center gap-2">
                        <span className="hidden sm:inline">{t('Records per page')}</span>
                        <select
                            value={pageSize}
                            onChange={(e) => {
                                const val = e.target.value;
                                onPageSizeChange?.(val === 'All' ? 'All' : Number(val));
                            }}
                            className="px-2 py-1.5 text-sm border border-gray-300 dark:border-slate-700 rounded bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                        >
                            {pageSizeOptions.map((option) => (
                                <option key={option} value={option}>{option === 'All' ? t('All') : t('{n}', { n: option })}</option>
                            ))}
                        </select>
                        <span className="hidden sm:inline">
                            {totalItems > 0 ? (
                                t('Showing {start} to {end} of {total} entries', { start, end, total: totalItems })
                            ) : (
                                t('No records')
                            )}
                        </span>
                        <span className="sm:hidden">
                            {totalItems > 0 ? t('{start}–{end} of {total}', { start, end, total: totalItems }) : t('No records')}
                        </span>
                    </div>
                ) : (
                    <span>
                        {totalItems > 0 ? (
                            t('Showing {start} to {end} of {total} entries', { start, end, total: totalItems })
                        ) : (
                            t('No records')
                        )}
                    </span>
                )}
            </div>

            {totalPages > 1 && (
                <div className="flex items-center gap-1">
                    <button
                        onClick={() => onPageChange?.(clampPage(currentPage - 1, totalPages))}
                        disabled={currentPage === 1}
                        className="p-2 text-gray-500 dark:text-slate-400 hover:bg-gray-100 dark:hover:bg-slate-800 rounded disabled:opacity-30 disabled:cursor-not-allowed transition"
                        title={t('Previous')}
                    >
                        <ChevronLeft className="w-4 h-4 rtl:-scale-x-100" />
                    </button>

                    <span className="sm:hidden px-2 text-xs text-gray-600 dark:text-slate-300">
                        {t('{n}', { n: currentPage })} / {t('{n}', { n: totalPages })}
                    </span>
                    <div className="hidden sm:flex items-center gap-1">
                        {pages.map((page) => (
                            <button
                                key={page}
                                onClick={() => onPageChange?.(page)}
                                className={`min-w-[32px] h-8 px-2 text-sm rounded transition ${
                                    currentPage === page
                                        ? 'bg-indigo-600 text-white font-medium'
                                        : 'text-gray-600 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800'
                                }`}
                            >
                                {t('{n}', { n: page })}
                            </button>
                        ))}
                    </div>

                    <button
                        onClick={() => onPageChange?.(clampPage(currentPage + 1, totalPages))}
                        disabled={currentPage === totalPages}
                        className="p-2 text-gray-500 dark:text-slate-400 hover:bg-gray-100 dark:hover:bg-slate-800 rounded disabled:opacity-30 disabled:cursor-not-allowed transition"
                        title={t('Next')}
                    >
                        <ChevronRight className="w-4 h-4 rtl:-scale-x-100" />
                    </button>
                </div>
            )}
        </div>
    );
}
