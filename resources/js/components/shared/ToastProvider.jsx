import React, { createContext, useContext, useState, useCallback } from 'react';
import { CheckCircle, XCircle, AlertCircle, Info, X } from 'lucide-react';
import { translate } from '../../lib/translate';
import { useLocale } from './LocaleProvider';

const ToastContext = createContext(null);

export function useToast() {
    const ctx = useContext(ToastContext);
    if (!ctx) throw new Error('useToast must be used within ToastProvider');
    return ctx;
}

const icons = {
    success: CheckCircle,
    error: XCircle,
    warning: AlertCircle,
    info: Info,
};

const styles = {
    success: 'bg-green-50 border-green-200 text-green-800',
    error: 'bg-red-50 border-red-200 text-red-800',
    warning: 'bg-amber-50 border-amber-200 text-amber-800',
    info: 'bg-blue-50 border-blue-200 text-blue-800',
};

const iconColors = {
    success: 'text-green-500',
    error: 'text-red-500',
    warning: 'text-amber-500',
    info: 'text-blue-500',
};

export default function ToastProvider({ children }) {
    // Subscribing re-renders visible toasts when the dictionary swaps —
    // translate() reads the live store so nothing else is needed.
    useLocale();
    const [toasts, setToasts] = useState([]);

    const remove = useCallback((id) => {
        setToasts((prev) => prev.filter((t) => t.id !== id));
    }, []);

    const toast = useCallback((message, type = 'info', duration = 4000) => {
        const id = Date.now() + Math.random();
        setToasts((prev) => [...prev, { id, message, type }]);
        if (duration > 0) {
            setTimeout(() => remove(id), duration);
        }
        return id;
    }, [remove]);

    const toastApi = {
        success: (msg, duration) => toast(msg, 'success', duration),
        error: (msg, duration) => toast(msg, 'error', duration),
        warning: (msg, duration) => toast(msg, 'warning', duration),
        info: (msg, duration) => toast(msg, 'info', duration),
        remove,
    };

    return (
        <ToastContext.Provider value={toastApi}>
            {children}
            <div className="fixed top-4 end-4 z-[9999] flex flex-col gap-2 max-w-sm">
                {toasts.map((t) => {
                    const Icon = icons[t.type] || Info;
                    return (
                        <div
                            key={t.id}
                            className={`flex items-start gap-3 px-4 py-3 rounded-lg border shadow-md animate-slide-in ${styles[t.type] || styles.info}`}
                            style={{ animation: 'slideIn 0.2s ease-out' }}
                        >
                            <Icon className={`w-5 h-5 flex-shrink-0 mt-0.5 ${iconColors[t.type] || iconColors.info}`} />
                            <p className="text-sm flex-1">{typeof t.message === 'string' ? translate(t.message) : t.message}</p>
                            <button
                                onClick={() => remove(t.id)}
                                className="text-gray-400 hover:text-gray-600 flex-shrink-0"
                                aria-label={translate('Dismiss')}
                            >
                                <X className="w-4 h-4" />
                            </button>
                        </div>
                    );
                })}
            </div>
        </ToastContext.Provider>
    );
}
