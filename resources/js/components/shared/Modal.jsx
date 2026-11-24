import React, { useEffect } from 'react';
import { X } from 'lucide-react';
import { registerBackInterceptor } from '../../native/backButton';
import { useT } from './LocaleProvider';

const sizeClasses = {
    sm: 'max-w-md',
    md: 'max-w-lg',
    lg: 'max-w-xl',
    xl: 'max-w-2xl',
    '2xl': 'max-w-3xl',
    full: 'max-w-full mx-4',
};

export default function Modal({
    isOpen,
    onClose,
    title,
    children,
    size = 'lg',
    footer,
    closeOnOverlayClick = true,
}) {
    const t = useT();
    // Hardware back dismisses the modal before navigating history (native
    // only — registration is a no-op in browsers). LIFO order means the
    // most recently opened modal closes first.
    useEffect(() => {
        if (!isOpen) return undefined;
        return registerBackInterceptor(() => {
            onClose?.();
            return true;
        });
    }, [isOpen]);

    if (!isOpen) return null;

    const handleOverlayClick = (e) => {
        if (e.target === e.currentTarget && closeOnOverlayClick) {
            onClose?.();
        }
    };

    return (
        <div
            className="fixed inset-0 z-50 flex items-end sm:items-center justify-center p-0 sm:p-4 bg-slate-950/60 transition"
            onClick={handleOverlayClick}
        >
            <div
                className={`bg-white dark:bg-slate-900 rounded-t-2xl sm:rounded-2xl shadow-2xl w-full ${sizeClasses[size]} border border-slate-200 dark:border-slate-800 overflow-hidden transform transition max-h-[94vh] sm:max-h-none flex flex-col`}
            >
                {/* Drag handle cue on phones (bottom-sheet style) */}
                <div className="sm:hidden flex justify-center pt-2 pb-1">
                    <div className="w-10 h-1 rounded-full bg-slate-300 dark:bg-slate-600" />
                </div>
                {title && (
                    <div className="flex items-center justify-between px-6 py-4 border-b border-slate-100 dark:border-slate-800">
                        <h3 className="text-lg font-semibold text-slate-800 dark:text-white">
                            {typeof title === 'string' ? t(title) : title}
                        </h3>
                        <button
                            onClick={onClose}
                            className="p-1.5 rounded-lg text-slate-400 dark:text-slate-500 hover:text-slate-700 dark:hover:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition"
                            aria-label={t('Close')}
                        >
                            <X className="w-5 h-5" />
                        </button>
                    </div>
                )}

                <div className="px-6 py-5 overflow-y-auto sm:max-h-[80vh] pb-[max(1.25rem,env(safe-area-inset-bottom))]">
                    {children}
                </div>

                {footer && (
                    <div className="px-6 py-4 border-t border-slate-100 dark:border-slate-800 pb-[max(1rem,env(safe-area-inset-bottom))]">
                        {footer}
                    </div>
                )}
            </div>
        </div>
    );
}
