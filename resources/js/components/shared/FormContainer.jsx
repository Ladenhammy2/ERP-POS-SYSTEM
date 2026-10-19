import React from 'react';
import Button from './Button';
import { ArrowLeft } from 'lucide-react';

export default function FormContainer({
    title,
    description,
    onBack,
    backLabel = 'Back',
    children,
    loading = false,
    className = '',
    actions = null,
}) {
    return (
        <div className={`space-y-3 sm:space-y-6 ${className}`}>
            <div className="flex items-start justify-between gap-4 flex-wrap">
                <div className="flex items-start gap-3">
                    {onBack && (
                        <Button onClick={onBack} icon={ArrowLeft} variant="secondary">
                            {backLabel}
                        </Button>
                    )}
                    <div>
                        <h2 className="text-lg sm:text-xl font-bold text-slate-800 dark:text-white">{title}</h2>
                        {description && (
                            <div className="text-slate-500 dark:text-slate-400 text-sm mt-1">{description}</div>
                        )}
                    </div>
                </div>
                {actions && (
                    <div className="flex items-center gap-2 flex-wrap">{actions}</div>
                )}
            </div>

            {loading ? (
                <p className="text-slate-500 dark:text-slate-400 text-sm">Loading...</p>
            ) : (
                <div className="space-y-3 sm:space-y-6">{children}</div>
            )}
        </div>
    );
}
