import React from 'react';
import { AlertTriangle, X } from 'lucide-react';
import { useT } from './LocaleProvider';

export default function DeleteConfirmation({
    isOpen,
    title = 'Delete item?',
    message = 'Are you sure you want to delete this item? This action cannot be undone.',
    confirmText = 'Delete',
    cancelText = 'Cancel',
    onConfirm,
    onCancel,
    loading = false,
}) {
    const t = useT();
    if (!isOpen) return null;

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50">
            <div className="bg-white dark:bg-slate-900 rounded-xl shadow-xl w-full max-w-md p-6 border border-gray-200 dark:border-slate-800">
                <div className="flex items-start gap-4">
                    <div className="p-2 bg-red-100 dark:bg-red-900/30 rounded-full text-red-600 dark:text-red-400">
                        <AlertTriangle className="w-6 h-6" />
                    </div>
                    <div className="flex-1">
                        <h3 className="text-lg font-semibold text-gray-900 dark:text-white">{t(title)}</h3>
                        <p className="text-sm text-gray-500 dark:text-slate-400 mt-2">{t(message)}</p>
                    </div>
                    <button
                        onClick={onCancel}
                        className="text-slate-400 dark:text-slate-500 hover:text-slate-700 dark:hover:text-slate-300"
                    >
                        <X className="w-5 h-5" />
                    </button>
                </div>

                <div className="flex justify-end gap-3 mt-6">
                    <button
                        type="button"
                        onClick={onCancel}
                        disabled={loading}
                        className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 disabled:opacity-50 transition"
                    >
                        {t(cancelText)}
                    </button>
                    <button
                        type="button"
                        onClick={onConfirm}
                        disabled={loading}
                        className="px-4 py-2 text-sm font-medium text-white bg-red-600 rounded-lg hover:bg-red-700 disabled:opacity-50 transition"
                    >
                        {loading ? t('Deleting...') : t(confirmText)}
                    </button>
                </div>
            </div>
        </div>
    );
}
