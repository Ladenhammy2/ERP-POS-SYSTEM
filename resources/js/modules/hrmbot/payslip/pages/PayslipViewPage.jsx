import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { useCurrencyFormatter, useLiveRefresh, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import Button from '../../../../components/shared/Button';
import { ArrowLeft, Receipt } from 'lucide-react';

export default function PayslipViewPage({ payslipId, onBack }) {
    const [payslip, setPayslip] = useState(null);
    const [loading, setLoading] = useState(true);
    const toast = useToast();
    const { toFixed } = useCurrencyFormatter();
    const { formatDate } = useDateFormatter();
    const t = useT();

    const fetchPayslip = useCallback(({ silent = false } = {}) => {
        if (!payslipId) return;
        if (!silent) setLoading(true);
        axios.get(`api/payslips/${payslipId}`)
            .then((res) => setPayslip(res.data.data))
            .catch((err) => { if (!silent) toast.error(err.response?.data?.message || t('Failed to load payslip')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [payslipId, toast]);

    useEffect(() => { fetchPayslip(); }, [fetchPayslip]);
    useLiveRefresh(() => fetchPayslip({ silent: true }));

    if (loading) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Payslips')}</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Loading payslip...')}</p>
            </div>
        );
    }

    if (!payslip) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Payslips')}</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Payslip not found.')}</p>
            </div>
        );
    }

    const cur1 = payslip.currency_code;
    const cur2 = payslip.currency_code_2;
    const hasCur2 = !!cur2;

    const allowances1 = (payslip.items || []).filter((it) => it.type === 'allowance' && it.currency_code === cur1);
    const allowances2 = hasCur2 ? (payslip.items || []).filter((it) => it.type === 'allowance' && it.currency_code === cur2) : [];
    const deductions1 = (payslip.items || []).filter((it) => it.type === 'deduction' && it.currency_code === cur1);
    const deductions2 = hasCur2 ? (payslip.items || []).filter((it) => it.type === 'deduction' && it.currency_code === cur2) : [];

    const fmt = (val, cur) => `${toFixed(val)} ${cur}`;

    const statusColors = {
        draft: 'bg-gray-100 text-gray-700 dark:bg-slate-700 dark:text-slate-300',
        approved: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',
        paid: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
        cancelled: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
    };

    const renderCurrencySection = (currency, basicSalary, allowances, deductions, taxAmount, grossPay, totalDeductions, netPay) => (
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">
            <div className="px-4 py-3 border-b border-slate-200 dark:border-slate-800">
                <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-300">{t('Salary in {currency}', { currency })}</h4>
            </div>

            {/* Earnings */}
            <div className="overflow-x-auto">
                <table className="w-full">
                    <thead>
                        <tr className="bg-slate-50 dark:bg-slate-800 border-b border-slate-200 dark:border-slate-700">
                            <th className="px-4 py-2 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">{t('Earnings ({currency})', { currency })}</th>
                            <th className="px-4 py-2 text-right text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">{t('Amount')}</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr className="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                            <td className="px-4 py-2.5 text-sm text-slate-700 dark:text-slate-300">{t('Basic Salary')}</td>
                            <td className="px-4 py-2.5 text-sm text-right text-slate-700 dark:text-slate-300">{fmt(basicSalary, currency)}</td>
                        </tr>
                        {allowances.map((item, i) => (
                            <tr key={`a-${i}`} className="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                                <td className="px-4 py-2.5 text-sm text-slate-700 dark:text-slate-300">{item.name}</td>
                                <td className="px-4 py-2.5 text-sm text-right text-slate-700 dark:text-slate-300">{fmt(item.amount, currency)}</td>
                            </tr>
                        ))}
                        <tr className="font-semibold border-t border-slate-200 dark:border-slate-700">
                            <td className="px-4 py-2.5 text-sm text-slate-800 dark:text-white">{t('Gross Pay ({currency})', { currency })}</td>
                            <td className="px-4 py-2.5 text-sm text-right text-slate-800 dark:text-white">{fmt(grossPay, currency)}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            {/* Deductions */}
            <div className="overflow-x-auto border-t border-slate-200 dark:border-slate-800">
                <table className="w-full">
                    <thead>
                        <tr className="bg-slate-50 dark:bg-slate-800 border-b border-slate-200 dark:border-slate-700">
                            <th className="px-4 py-2 text-left text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">{t('Deductions ({currency})', { currency })}</th>
                            <th className="px-4 py-2 text-right text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">{t('Amount')}</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                        {deductions.length === 0 && (
                            <tr>
                                <td colSpan={2} className="px-4 py-3 text-center text-sm text-slate-400 dark:text-slate-500">{t('No deductions')}</td>
                            </tr>
                        )}
                        {deductions.map((item, i) => (
                            <tr key={`d-${i}`} className="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                                <td className="px-4 py-2.5 text-sm text-slate-700 dark:text-slate-300">{item.name}</td>
                                <td className="px-4 py-2.5 text-sm text-right text-slate-700 dark:text-slate-300">{fmt(item.amount, currency)}</td>
                            </tr>
                        ))}
                        <tr className="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                            <td className="px-4 py-2.5 text-sm text-slate-700 dark:text-slate-300">{t('Tax')}</td>
                            <td className="px-4 py-2.5 text-sm text-right text-slate-700 dark:text-slate-300">{fmt(taxAmount, currency)}</td>
                        </tr>
                        <tr className="font-semibold border-t border-slate-200 dark:border-slate-700">
                            <td className="px-4 py-2.5 text-sm text-slate-800 dark:text-white">{t('Total Deductions ({currency})', { currency })}</td>
                            <td className="px-4 py-2.5 text-sm text-right text-slate-800 dark:text-white">{fmt(parseFloat(totalDeductions) + parseFloat(taxAmount), currency)}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            {/* Net Pay */}
            <div className="px-4 py-3 border-t-2 border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50">
                <div className="flex justify-between items-center">
                    <span className="font-bold text-slate-900 dark:text-white">{t('Net Pay ({currency})', { currency })}</span>
                    <span className="font-bold text-lg text-indigo-600 dark:text-indigo-400">{fmt(netPay, currency)}</span>
                </div>
            </div>
        </div>
    );

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <Receipt className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-slate-800 dark:text-white">{t('Payslip #{num}', { num: payslip.payslip_number })}</h2>
                        <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">{t('Payslip details and breakdown.')}</p>
                    </div>
                </div>
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Payslips')}</Button>
            </div>

            {/* Header info */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                    <div>
                        <p className="text-xs text-slate-400 dark:text-slate-500 uppercase font-medium">{t('Employee')}</p>
                        <p className="text-sm font-medium text-slate-800 dark:text-white mt-1">
                            {payslip.employee ? `${payslip.employee.first_name} ${payslip.employee.last_name}` : '-'}
                        </p>
                    </div>
                    <div>
                        <p className="text-xs text-slate-400 dark:text-slate-500 uppercase font-medium">{t('Employee #')}</p>
                        <p className="text-sm font-medium text-slate-800 dark:text-white mt-1">{payslip.employee?.employee_number || '-'}</p>
                    </div>
                    <div>
                        <p className="text-xs text-slate-400 dark:text-slate-500 uppercase font-medium">{t('Department')}</p>
                        <p className="text-sm font-medium text-slate-800 dark:text-white mt-1">{payslip.employee?.department?.name || '-'}</p>
                    </div>
                    <div>
                        <p className="text-xs text-slate-400 dark:text-slate-500 uppercase font-medium">{t('Job Title')}</p>
                        <p className="text-sm font-medium text-slate-800 dark:text-white mt-1">{payslip.employee?.job_title || '-'}</p>
                    </div>
                    <div>
                        <p className="text-xs text-slate-400 dark:text-slate-500 uppercase font-medium">{t('Period')}</p>
                        <p className="text-sm font-medium text-slate-800 dark:text-white mt-1">{payslip.payroll_period?.name || '-'}</p>
                    </div>
                    <div>
                        <p className="text-xs text-slate-400 dark:text-slate-500 uppercase font-medium">{t('Pay Date')}</p>
                        <p className="text-sm font-medium text-slate-800 dark:text-white mt-1">{formatDate(payslip.pay_date) || payslip.pay_date || '-'}</p>
                    </div>
                    <div>
                        <p className="text-xs text-slate-400 dark:text-slate-500 uppercase font-medium">{t('Payment Method')}</p>
                        <p className="text-sm font-medium text-slate-800 dark:text-white mt-1 capitalize">{payslip.payment_method ? t(payslip.payment_method.replace('_', ' ')) : '-'}</p>
                    </div>
                    <div>
                        <p className="text-xs text-slate-400 dark:text-slate-500 uppercase font-medium">{t('Status')}</p>
                        <span className={`inline-flex mt-1 px-2 py-1 text-xs font-medium rounded-full ${statusColors[payslip.status] || statusColors.draft}`}>
                            {t(payslip.status)}
                        </span>
                    </div>
                </div>
            </div>

            {/* Currency sections side by side */}
            <div className={`grid gap-4 ${hasCur2 ? 'grid-cols-1 lg:grid-cols-2' : 'grid-cols-1'}`}>
                {renderCurrencySection(
                    cur1, payslip.basic_salary, allowances1, deductions1,
                    payslip.tax_amount, payslip.gross_pay, payslip.total_deductions, payslip.net_pay
                )}
                {hasCur2 && renderCurrencySection(
                    cur2, payslip.basic_salary_2, allowances2, deductions2,
                    payslip.tax_amount_2, payslip.gross_pay_2, payslip.total_deductions_2, payslip.net_pay_2
                )}
            </div>

            {/* Notes */}
            {payslip.notes && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <p className="text-xs text-slate-400 dark:text-slate-500 uppercase font-medium mb-2">{t('Notes')}</p>
                    <p className="text-sm text-slate-700 dark:text-slate-300">{payslip.notes}</p>
                </div>
            )}

            {/* Meta */}
            <div className="text-xs text-slate-400 dark:text-slate-500 text-center">
                {t('Generated: {date} | Payslip #: {num}', { date: formatDate(payslip.generated_at) || '—', num: payslip.payslip_number })}
            </div>
        </div>
    );
}
