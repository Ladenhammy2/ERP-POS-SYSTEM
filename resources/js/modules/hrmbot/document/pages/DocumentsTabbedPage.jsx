import React, { useState } from 'react';
import { FileText, List, Clock, CheckCircle, XCircle, AlertTriangle, Upload, Settings as SettingsIcon } from 'lucide-react';
import DocumentPage from './DocumentPage';
import { useT } from '../../../../components/shared';
import DocumentTypePage from './DocumentTypePage';

const TABS = [
    { key: 'documents', label: t('Document Management'), icon: FileText },
    { key: 'document_types', label: t('Document Types'), icon: List },
];

export default function DocumentsTabbedPage({ permissions = [], onReview, onView, onManageTypes, initialTab = 'documents' }) {
    const t = useT();
    const canManageTypes = permissions.includes('document_type.manage');
    const [activeTab, setActiveTab] = useState(
        initialTab === 'document_types' && !canManageTypes ? 'documents' : initialTab
    );

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <FileText className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Documents')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage documents and document types.')}</p>
                </div>
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex gap-1 overflow-x-auto">
                    {TABS.filter((tab) => tab.key !== 'document_types' || canManageTypes).map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}
                            >
                                <Icon className="w-4 h-4" />
                                {t(tab.label)}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {activeTab === 'documents' && (
                <DocumentPage
                    permissions={permissions}
                    onReview={onReview}
                    onView={onView}
                    onManageTypes={canManageTypes ? () => setActiveTab('document_types') : undefined}
                />
            )}
            {activeTab === 'document_types' && canManageTypes && (
                <DocumentTypePage permissions={permissions} onBack={() => setActiveTab('documents')} />
            )}
        </div>
    );
}
