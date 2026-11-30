import React from 'react';
import { Printer, X } from 'lucide-react';
import { useCurrencyFormatter, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { printHtml } from '../../../../native/print';

export default function PayslipView({ payslip, onClose }) {
    const { toFixed } = useCurrencyFormatter();
    const { formatDate } = useDateFormatter();
    const t = useT();
    if (!payslip) return null;

    const cur1 = payslip.currency_code;
    const cur2 = payslip.currency_code_2;
    const hasCur2 = !!cur2;

    const allowances1 = (payslip.items || []).filter((it) => it.type === 'allowance' && it.currency_code === cur1);
    const allowances2 = hasCur2 ? (payslip.items || []).filter((it) => it.type === 'allowance' && it.currency_code === cur2) : [];
    const deductions1 = (payslip.items || []).filter((it) => it.type === 'deduction' && it.currency_code === cur1);
    const deductions2 = hasCur2 ? (payslip.items || []).filter((it) => it.type === 'deduction' && it.currency_code === cur2) : [];

    const fmt = (val, cur) => `${toFixed(val)} ${cur}`;

    const handlePrint = () => {
        const printContent = document.getElementById('payslip-print-area');
        const html = `
            <html><head><title>${t('Payslip {num}', { num: payslip.payslip_number })}</title>
            <style>
                body { font-family: sans-serif; padding: 40px; color: #1e293b; }
                table { width: 100%; border-collapse: collapse; margin-top: 16px; }
                th, td { padding: 10px 12px; text-align: left; border-bottom: 1px solid #e2e8f0; font-size: 13px; }
                th { background: #f1f5f9; font-weight: 600; }
                .header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 24px; }
                .header h1 { font-size: 22px; margin: 0; }
                .header p { margin: 4px 0; font-size: 13px; color: #64748b; }
                .currency-section { margin-bottom: 24px; }
                .currency-title { font-size: 16px; font-weight: bold; margin-bottom: 8px; padding-bottom: 4px; border-bottom: 2px solid #cbd5e1; }
                .summary-row { display: flex; justify-content: space-between; padding: 8px 0; font-size: 14px; }
                .total { border-top: 2px solid #1e293b; margin-top: 8px; padding-top: 12px; font-size: 18px; font-weight: bold; }
            </style></head><body>${printContent.innerHTML}</body></html>
        `;
        const win = window.open('', '_blank');
        if (!win) {
            // Android WebView can't open popups — print via the native bridge.
            printHtml(html, t('Payslip {num}', { num: payslip.payslip_number }));
            return;
        }
        win.document.write(html);
        win.document.close();
        win.focus();
        win.print();
    };

    const renderCurrencySection = (currency, basicSalary, allowances, deductions, taxAmount, grossPay, totalDeductions, netPay) => (
        <div className="currency-section">
            <div className="currency-title">{t('Salary in {currency}', { currency })}</div>

            <table>
                <thead>
                    <tr><th>{t('Earnings ({currency})', { currency })}</th><th style={{ textAlign: 'right' }}>{t('Amount')}</th></tr>
                </thead>
                <tbody>
                    <tr>
                        <td>{t('Basic Salary')}</td>
                        <td style={{ textAlign: 'right' }}>{fmt(basicSalary, currency)}</td>
                    </tr>
                    {allowances.map((item, i) => (
                        <tr key={`a-${i}`}>
                            <td>{item.name}</td>
                            <td style={{ textAlign: 'right' }}>{fmt(item.amount, currency)}</td>
                        </tr>
                    ))}
                    <tr style={{ fontWeight: 'bold' }}>
                        <td>{t('Gross Pay ({currency})', { currency })}</td>
                        <td style={{ textAlign: 'right' }}>{fmt(grossPay, currency)}</td>
                    </tr>
                </tbody>
            </table>

            <table style={{ marginTop: '16px' }}>
                <thead>
                    <tr><th>{t('Deductions ({currency})', { currency })}</th><th style={{ textAlign: 'right' }}>{t('Amount')}</th></tr>
                </thead>
                <tbody>
                    {deductions.length === 0 && (
                        <tr><td colSpan={2} style={{ textAlign: 'center', color: '#94a3b8' }}>{t('No deductions')}</td></tr>
                    )}
                    {deductions.map((item, i) => (
                        <tr key={`d-${i}`}>
                            <td>{item.name}</td>
                            <td style={{ textAlign: 'right' }}>{fmt(item.amount, currency)}</td>
                        </tr>
                    ))}
                    <tr>
                        <td>{t('Tax')}</td>
                        <td style={{ textAlign: 'right' }}>{fmt(taxAmount, currency)}</td>
                    </tr>
                    <tr style={{ fontWeight: 'bold' }}>
                        <td>{t('Total Deductions ({currency})', { currency })}</td>
                        <td style={{ textAlign: 'right' }}>{fmt(parseFloat(totalDeductions) + parseFloat(taxAmount), currency)}</td>
                    </tr>
                </tbody>
            </table>

            <div style={{ marginTop: '16px', borderTop: '2px solid #1e293b', paddingTop: '12px' }}>
                <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: '18px', fontWeight: 'bold' }}>
                    <span>{t('Net Pay ({currency})', { currency })}</span>
                    <span>{fmt(netPay, currency)}</span>
                </div>
            </div>
        </div>
    );

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 overflow-y-auto">
            <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-2xl max-w-2xl w-full max-h-[90vh] overflow-y-auto">
                {/* Header bar */}
                <div className="flex items-center justify-between p-4 border-b border-gray-200 dark:border-slate-800 sticky top-0 bg-white dark:bg-slate-900 z-10">
                    <h3 className="text-lg font-bold text-gray-800 dark:text-white">{t('Payslip Detail')}</h3>
                    <div className="flex items-center gap-2">
                        {['approved', 'paid'].includes(payslip.status) && (
                            <button
                                onClick={handlePrint}
                                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition"
                            >
                                <Printer className="w-4 h-4" /> {t('Print')}
                            </button>
                        )}
                        <button
                            onClick={onClose}
                            className="p-1.5 text-gray-500 hover:bg-gray-100 dark:hover:bg-slate-800 rounded-lg transition"
                        >
                            <X className="w-5 h-5" />
                        </button>
                    </div>
                </div>

                {/* Printable area */}
                <div id="payslip-print-area" className="p-6">
                    <div className="header">
                        <div>
                            <h1 style={{ fontSize: '22px', margin: 0, fontWeight: 'bold' }}>{t('Payslip')}</h1>
                            <p style={{ margin: '4px 0', fontSize: '13px', color: '#64748b' }}>#{payslip.payslip_number}</p>
                        </div>
                        <div style={{ textAlign: 'right' }}>
                            <p style={{ margin: '4px 0', fontSize: '13px', color: '#64748b' }}>{t('Period:')} {payslip.payroll_period?.name || '-'}</p>
                            <p style={{ margin: '4px 0', fontSize: '13px', color: '#64748b' }}>{t('Pay Date:')} {formatDate(payslip.pay_date) || payslip.pay_date || '-'}</p>
                            <p style={{ margin: '4px 0', fontSize: '13px', color: '#64748b' }}>{t('Status:')} {t(payslip.status)}</p>
                        </div>
                    </div>

                    {/* Employee info */}
                    <div style={{ background: '#f8fafc', borderRadius: '8px', padding: '16px', marginBottom: '16px' }}>
                        <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '8px', fontSize: '13px' }}>
                            <div><strong>{t('Employee:')}</strong> {payslip.employee ? `${payslip.employee.first_name} ${payslip.employee.last_name}` : '-'}</div>
                            <div><strong>{t('Employee #:')}</strong> {payslip.employee?.employee_number || '-'}</div>
                            <div><strong>{t('Department:')}</strong> {payslip.employee?.department?.name || '-'}</div>
                            <div><strong>{t('Job Title:')}</strong> {payslip.employee?.job_title || '-'}</div>
                        </div>
                    </div>

                    {/* Currency 1 */}
                    {renderCurrencySection(
                        cur1, payslip.basic_salary, allowances1, deductions1,
                        payslip.tax_amount, payslip.gross_pay, payslip.total_deductions, payslip.net_pay
                    )}

                    {/* Currency 2 */}
                    {hasCur2 && renderCurrencySection(
                        cur2, payslip.basic_salary_2, allowances2, deductions2,
                        payslip.tax_amount_2, payslip.gross_pay_2, payslip.total_deductions_2, payslip.net_pay_2
                    )}

                    {payslip.notes && (
                        <div style={{ marginTop: '24px', fontSize: '13px', color: '#64748b' }}>
                            <strong>{t('Notes:')}</strong> {payslip.notes}
                        </div>
                    )}

                    <div style={{ marginTop: '24px', fontSize: '12px', color: '#94a3b8', textAlign: 'center' }}>
                        {t('Payment Method: {method} | Generated: {date}', { method: payslip.payment_method ? t(payslip.payment_method.replace('_', ' ')) : '—', date: formatDate(payslip.generated_at) || '—' })}
                    </div>
                </div>
            </div>
        </div>
    );
}
