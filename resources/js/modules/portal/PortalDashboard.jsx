import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { KpiCard, Button, useCurrencyFormatter, useT } from '../../components/shared';
import { CalendarX, Receipt, Clock, Gift, ArrowRight } from 'lucide-react';

export default function PortalDashboard({ user, onNavigate }) {
    const t = useT();
    const [profile, setProfile] = useState(null);
    const [payslips, setPayslips] = useState([]);
    const [leaveBalances, setLeaveBalances] = useState([]);
    const [leaveRequests, setLeaveRequests] = useState([]);
    const [allowances, setAllowances] = useState([]);
    const [deductions, setDeductions] = useState([]);
    const [loading, setLoading] = useState(true);
    const { formatAmount } = useCurrencyFormatter();

    useEffect(() => {
        Promise.all([
            axios.get('api/self/profile').catch(() => null),
            axios.get('api/self/payslips').catch(() => null),
            axios.get('api/self/leave-balances').catch(() => null),
            axios.get('api/self/leave-requests').catch(() => null),
            axios.get('api/self/allowances').catch(() => null),
            axios.get('api/self/deductions').catch(() => null),
        ]).then(([prof, pay, lb, lr, al, ded]) => {
            setProfile(prof?.data?.data || null);
            setPayslips(pay?.data?.data || []);
            setLeaveBalances(lb?.data?.data || []);
            setLeaveRequests(lr?.data?.data || []);
            setAllowances(al?.data?.data || []);
            setDeductions(ded?.data?.data || []);
            setLoading(false);
        });
    }, []);

    const currentYear = new Date().getFullYear();
    const currentYearBalances = leaveBalances.filter((b) => b.year === currentYear);
    const totalLeaveRemaining = currentYearBalances.reduce((sum, b) => {
        return sum + (parseFloat(b.allocated_days || 0) - parseFloat(b.used_days || 0) + parseFloat(b.carried_forward_days || 0));
    }, 0);

    const pendingRequests = leaveRequests.filter((r) => r.status === 'pending').length;
    const latestPayslip = payslips[0];
    const totalAllowances = allowances.length;
    const totalDeductions = deductions.length;

    const renderMoneyValue = (primaryAmount, primaryCode, secondaryAmount, secondaryCode) => {
        const hasPrimary = primaryAmount != null && primaryCode;
        const hasSecondary = secondaryAmount != null && Number(secondaryAmount) > 0 && secondaryCode;

        if (!hasPrimary && !hasSecondary) {
            return '-';
        }

        return (
            <div className="flex flex-col">
                {hasPrimary && (
                    <span>{formatAmount(primaryAmount)} {primaryCode}</span>
                )}
                {hasSecondary && (
                    <span className="text-sm font-semibold text-gray-500 dark:text-slate-400">
                        {formatAmount(secondaryAmount)} {secondaryCode}
                    </span>
                )}
            </div>
        );
    };

    const quickLinks = [
        { label: t('My Profile'), icon: '👤', key: 'portal_profile' },
        { label: t('My Payslips'), icon: '📄', key: 'portal_payslips' },
        { label: t('My Leave'), icon: '🏖️', key: 'portal_leave' },
        { label: t('My Allowances & Deductions'), icon: '💰', key: 'portal_allowances' },
    ];

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">
                    {t('Welcome, {name}!', { name: profile ? `${profile.first_name} ${profile.last_name}` : user.name })}
                </h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Here\'s your employee overview.')}</p>
            </div>

            {/* KPI Cards */}
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <KpiCard
                    title={t('Leave Remaining')}
                    value={t('{n} days', { n: totalLeaveRemaining.toFixed(1) })}
                    icon={CalendarX}
                    color="indigo"
                />
                <KpiCard
                    title={t('Pending Leave Requests')}
                    value={pendingRequests}
                    icon={Clock}
                    color="amber"
                />
                <KpiCard
                    title={t('Latest Net Pay')}
                    value={latestPayslip ? renderMoneyValue(latestPayslip.net_pay, latestPayslip.currency_code, latestPayslip.net_pay_2, latestPayslip.currency_code_2) : '-'}
                    icon={Receipt}
                    color="green"
                />
                <KpiCard
                    title={t('Allowances / Deductions')}
                    value={`${totalAllowances} / ${totalDeductions}`}
                    icon={Gift}
                    color="purple"
                />
            </div>

            {/* Quick Links */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Quick Access')}</h3>
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                    {quickLinks.map((link) => (
                        <Button
                            key={link.key}
                            onClick={() => onNavigate?.(link.key)}
                            variant="outline"
                            className="flex items-center justify-between p-4 rounded-xl border border-gray-200 dark:border-slate-800 hover:border-indigo-300 dark:hover:border-indigo-700 hover:bg-indigo-50 dark:hover:bg-indigo-900/20 transition group w-full"
                        >
                            <span className="flex items-center gap-3">
                                <span className="text-2xl">{link.icon}</span>
                                <span className="text-sm font-medium text-gray-700 dark:text-slate-300">{link.label}</span>
                            </span>
                            <ArrowRight className="w-4 h-4 text-gray-400 group-hover:text-indigo-500 transition" />
                        </Button>
                    ))}
                </div>
            </div>

            {/* Recent Payslips */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                <h3 className="text-base font-semibold text-gray-800 dark:text-white mb-4">{t('Recent Payslips')}</h3>
                {payslips.length === 0 ? (
                    <p className="text-sm text-gray-400 dark:text-slate-500">{t('No payslips available.')}</p>
                ) : (
                    <div className="space-y-2">
                        {payslips.slice(0, 5).map((p) => (
                            <div key={p.id} className="flex items-center justify-between p-3 rounded-lg bg-gray-50 dark:bg-slate-800/50">
                                <div>
                                    <p className="text-sm font-medium text-gray-700 dark:text-slate-300">
                                        {p.payroll_period?.name || t('N/A')}
                                    </p>
                                    <p className="text-xs text-gray-500 dark:text-slate-400">
                                        {t('Pay Date: {date}', { date: p.pay_date || '—' })}
                                    </p>
                                </div>
                                <div className="text-right">
                                    <div className="text-sm font-bold text-gray-800 dark:text-white">
                                        {renderMoneyValue(p.net_pay, p.currency_code, p.net_pay_2, p.currency_code_2)}
                                    </div>
                                    <span className={`text-xs ${p.status === 'paid' ? 'text-green-600' : 'text-amber-600'}`}>
                                        {t(p.status)}
                                    </span>
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </div>
    );
}
