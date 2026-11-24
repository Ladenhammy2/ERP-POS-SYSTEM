import React from 'react';
import { LayoutDashboard, ShoppingCart, ReceiptText, CreditCard, Menu } from 'lucide-react';
import { useT } from './LocaleProvider';

/**
 * Bottom tab bar shown on <lg screens. Primary destinations are permission-
 * gated; anything else lives behind "Menu" which opens the sidebar drawer.
 * The POS tab sits in the center as a raised circular action button.
 */
export default function MobileTabBar({ activeKey, onNavigate, onToggleMobileSidebar, permissions = [], posButtonKey = null }) {
    const t = useT();
    const tabs = [
        { label: t('Home'), icon: LayoutDashboard, key: 'home', active: activeKey === 'home' },
        permissions.includes('sales.manage') || permissions.includes('sales.view')
            ? { label: t('Sales'), icon: ReceiptText, key: 'pos.sales', active: activeKey === 'pos.sales' }
            : null,
        posButtonKey && permissions.includes('pos_terminal.view')
            ? { label: t('POS'), icon: ShoppingCart, key: posButtonKey, active: activeKey === posButtonKey, center: true }
            : null,
        permissions.includes('purchases.manage') || permissions.includes('purchases.view')
            ? { label: t('Purchases'), icon: CreditCard, key: 'pos.purchases', active: activeKey === 'pos.purchases' }
            : null,
        { label: t('Menu'), icon: Menu, active: false, onPress: () => onToggleMobileSidebar?.() },
    ].filter(Boolean);

    return (
        <nav className="lg:hidden fixed bottom-0 inset-x-0 z-40 bg-white dark:bg-slate-900 border-t border-gray-200 dark:border-slate-800 pb-[env(safe-area-inset-bottom)]">
            <div className="flex items-stretch h-14">
                {tabs.map((tab) => {
                    const Icon = tab.icon;
                    if (tab.center) {
                        return (
                            <button
                                key={tab.label}
                                type="button"
                                onClick={() => (tab.onPress ? tab.onPress() : onNavigate?.(tab.key))}
                                className="flex-1 flex flex-col items-center justify-start min-h-[56px] transition"
                                aria-label={t(tab.label)}
                            >
                                <span className={`-mt-5 w-12 h-12 rounded-full flex items-center justify-center shadow-lg shadow-indigo-600/30 border-4 border-gray-50 dark:border-slate-950 transition ${
                                    tab.active
                                        ? 'bg-indigo-700 text-white'
                                        : 'bg-indigo-600 text-white'
                                }`}>
                                    <Icon className="w-5 h-5" />
                                </span>
                                <span className={`text-[10px] font-medium mt-0.5 ${
                                    tab.active ? 'text-indigo-600 dark:text-indigo-400' : 'text-gray-500 dark:text-slate-400'
                                }`}>
                                    {t(tab.label)}
                                </span>
                            </button>
                        );
                    }
                    return (
                        <button
                            key={tab.label}
                            type="button"
                            onClick={() => (tab.onPress ? tab.onPress() : onNavigate?.(tab.key))}
                            className={`flex-1 flex flex-col items-center justify-center gap-0.5 min-h-[56px] transition ${
                                tab.active
                                    ? 'text-indigo-600 dark:text-indigo-400'
                                    : 'text-gray-500 dark:text-slate-400'
                            }`}
                        >
                            <Icon className="w-5 h-5" />
                            <span className="text-[10px] font-medium">{t(tab.label)}</span>
                        </button>
                    );
                })}
            </div>
        </nav>
    );
}
