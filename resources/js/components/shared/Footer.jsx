import React from 'react';
import { moduleNameForKey } from '../../moduleRegistry';
import { useModuleMeta } from '../../navigation/enabledModules';
import { useT } from './LocaleProvider';

export default function Footer({ activeKey = null }) {
    const t = useT();
    const year = new Date().getFullYear();
    const moduleMeta = useModuleMeta();
    const moduleName = activeKey ? moduleNameForKey[activeKey] : null;
    const moduleVersion = moduleName ? moduleMeta?.[moduleName]?.version : null;

    return (
        <footer className="hidden lg:flex h-12 bg-white dark:bg-slate-900 border-t border-gray-200 dark:border-slate-800 items-center justify-between px-4 lg:px-6">
            <p className="text-xs text-gray-400 dark:text-slate-400">
                &copy; {year} {t('SehaCore. All rights reserved.')}
            </p>
            {moduleName && moduleVersion && (
                <span className="text-xs text-gray-400 dark:text-slate-500">
                    {moduleMeta[moduleName].title || moduleName} · v{moduleVersion}
                </span>
            )}
        </footer>
    );
}
