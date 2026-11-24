import React from 'react';
import { Button, useT } from '../../components/shared';
import { ArrowLeft, MessageCircleMore } from 'lucide-react';

export default function ChatPage({ onBack }) {
    const t = useT();
    return (
        <div className="min-h-full w-full bg-[#eef4fb] dark:bg-slate-950">
            <div className="w-full space-y-6 px-3 py-4 lg:px-4 lg:py-5">
                <div className="flex items-start justify-between gap-4 flex-wrap border-b border-slate-200 pb-4 dark:border-slate-800">
                    <div>
                        <h2 className="text-2xl font-bold text-slate-900 dark:text-white">{t('Chat')}</h2>
                        <p className="text-sm text-slate-500 dark:text-slate-400 mt-2">
                            {t('Internal chat has not been connected in this workspace yet.')}
                        </p>
                    </div>
                    <Button type="button" variant="secondary" icon={ArrowLeft} onClick={onBack}>
                        {t('Back to Home')}
                    </Button>
                </div>

                <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-12 text-center shadow-sm">
                    <div className="w-16 h-16 mx-auto rounded-2xl bg-indigo-100 dark:bg-indigo-900/30 flex items-center justify-center mb-4">
                        <MessageCircleMore className="w-8 h-8 text-indigo-600 dark:text-indigo-400" />
                    </div>
                    <h3 className="text-lg font-semibold text-slate-900 dark:text-white">{t('Chat coming soon')}</h3>
                    <p className="text-sm text-slate-500 dark:text-slate-400 mt-2 max-w-xl mx-auto">
                        {t('The navigation entry is ready, but the actual chat workspace has not been implemented in this system yet.')}
                    </p>
                </div>
            </div>
        </div>
    );
}
