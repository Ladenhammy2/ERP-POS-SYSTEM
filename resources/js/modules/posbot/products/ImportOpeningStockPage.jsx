import React from 'react';

export default function ImportOpeningStockPage({ permissions = [] }) {
    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">Import Opening Stock</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">Bulk import opening stock via CSV/Excel.</p>
            </div>
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-12 text-center">
                <p className="text-gray-400 dark:text-slate-500 text-sm">Opening stock import tool coming soon.</p>
            </div>
        </div>
    );
}
