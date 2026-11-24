import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { DataTable, Modal, useCurrencyFormatter, useT } from '../../components/shared';
import { Eye } from 'lucide-react';

export default function MyPayslips() {
    const [payslips, setPayslips] = useState([]);
    const [loading, setLoading] = useState(true);
    const [viewing, setViewing] = useState(null);
    const [viewLoading, setViewLoading] = useState(false);
    const { formatAmount } = useCurrencyFormatter();
    const t = useT();

    useEffect(() => {
        axios.get('api/self/payslips')
            .then((res) => setPayslips(res.data.data))
            .catch(() => {})
            .finally(() => setLoading(false));
    }, []);

    const handleView = async (payslip) => {
        setViewLoading(true);
        try {
            const res = await axios.get(`api/self/payslips/${payslip.id}`);
            setViewing(res.data.data);
        } catch {
            setViewing(payslip);
        } finally {
            setViewLoading(false);
        }
    };

    const fmt = (val) => formatAmount(val);

    const hasCurrency2 = (row) => row.currency_code_2 && row.basic_salary_2 > 0;

    const rowActions = [
        {
            label: t('View Details'),
            icon: Eye,
            disabled: viewLoading,
            onClick: (row) => handleView(row),
        },
    ];

    const columns = [
        { key: 'payroll_period', label: t('Period'), sortable: true, render: (row) => row.payroll_period?.name || t('N/A') },
        { key: 'pay_date', label: t('Pay Date'), sortable: true },
        {
            key: 'gross_pay',
            label: t('Gross Pay'),
            sortable: true,
            render: (row) => (
                <div className="flex flex-col">
                    <span className="text-gray-700 dark:text-slate-300">{fmt(row.gross_pay)} {row.currency_code}</span>
                    {hasCurrency2(row) && (
                        <span className="text-xs text-gray-500 dark:text-slate-400">{fmt(row.gross_pay_2)} {row.currency_code_2}</span>
                    )}
                </div>
            ),
        },
        {
            key: 'total_allowances',
            label: t('Allowances'),
            sortable: true,
            render: (row) => (
                <div className="flex flex-col">
                    <span className="text-green-600 dark:text-green-400">{fmt(row.total_allowances)} {row.currency_code}</span>
                    {hasCurrency2(row) && (
                        <span className="text-xs text-green-500 dark:text-green-500/70">{fmt(row.total_allowances_2)} {row.currency_code_2}</span>
                    )}
                </div>
            ),
        },
        {
            key: 'total_deductions',
            label: t('Deductions'),
            sortable: true,
            render: (row) => (
                <div className="flex flex-col">
                    <span className="text-red-600 dark:text-red-400">{fmt(row.total_deductions)} {row.currency_code}</span>
                    {hasCurrency2(row) && (
                        <span className="text-xs text-red-500 dark:text-red-500/70">{fmt(row.total_deductions_2)} {row.currency_code_2}</span>
                    )}
                </div>
            ),
        },
        {
            key: 'net_pay',
            label: t('Net Pay'),
            sortable: true,
            render: (row) => (
                <div className="flex flex-col">
                    <span className="font-bold text-green-600 dark:text-green-400">{fmt(row.net_pay)} {row.currency_code}</span>
                    {hasCurrency2(row) && (
                        <span className="text-xs font-semibold text-green-500 dark:text-green-500/70">{fmt(row.net_pay_2)} {row.currency_code_2}</span>
                    )}
                </div>
            ),
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${row.status === 'paid' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' : 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300'}`}>
                    {t(row.status)}
                </span>
            ),
        },
        {
            key: 'actions',
            label: t('Action'),
            sortable: false,
            render: (row) => <DataTable.ActionMenu actions={rowActions} row={row} buttonLabel="Action" />,
        },
    ];

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('My Payslips')}</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('View your payslip history and details.')}</p>
            </div>

            <DataTable
                title={t('Payslip History')}
                columns={columns}
                data={payslips}
                loading={loading}
                exportFilename="my-payslips"
            />

            {/* Payslip Detail Modal */}
            {viewing && (
                <Modal isOpen={!!viewing} onClose={() => setViewing(null)} title={t('Payslip - {period}', { period: viewing.payroll_period?.name || t('Details') })} size="lg">
                    <div className="space-y-4">
                        {/* Summary */}
                        <div className="grid grid-cols-2 gap-4">
                            <div className="bg-gray-50 dark:bg-slate-800/50 rounded-lg p-4">
                                <p className="text-xs text-gray-500 dark:text-slate-400">{t('Pay Date')}</p>
                                <p className="text-sm font-medium text-gray-800 dark:text-slate-200">{viewing.pay_date || '-'}</p>
                            </div>
                            <div className="bg-gray-50 dark:bg-slate-800/50 rounded-lg p-4">
                                <p className="text-xs text-gray-500 dark:text-slate-400">{t('Payslip Number')}</p>
                                <p className="text-sm font-medium text-gray-800 dark:text-slate-200">{viewing.payslip_number || '-'}</p>
                            </div>
                        </div>

                        {/* Earnings & Deductions */}
                        <div className="grid grid-cols-2 gap-4">
                            <div>
                                <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-2">{t('Earnings')} {hasCurrency2(viewing) && <span className="text-xs text-gray-400">({viewing.currency_code} / {viewing.currency_code_2})</span>}</h4>
                                <div className="space-y-2">
                                    <div className="flex justify-between text-sm">
                                        <span className="text-gray-600 dark:text-slate-400">{t('Basic Salary')}</span>
                                        <div className="flex flex-col items-end">
                                            <span className="font-medium text-gray-800 dark:text-slate-200">{fmt(viewing.basic_salary)} {viewing.currency_code}</span>
                                            {hasCurrency2(viewing) && (
                                                <span className="text-xs text-gray-500 dark:text-slate-400">{fmt(viewing.basic_salary_2)} {viewing.currency_code_2}</span>
                                            )}
                                        </div>
                                    </div>
                                    {viewing.items?.filter((i) => i.type === 'allowance').map((item) => (
                                        <div key={item.id} className="flex justify-between text-sm">
                                            <span className="text-gray-600 dark:text-slate-400">{item.name}</span>
                                            <span className="font-medium text-gray-800 dark:text-slate-200">{fmt(item.amount)} {item.currency_code}</span>
                                        </div>
                                    ))}
                                    <div className="flex justify-between text-sm pt-2 border-t border-gray-200 dark:border-slate-700">
                                        <span className="font-semibold text-gray-700 dark:text-slate-300">{t('Gross Pay')}</span>
                                        <div className="flex flex-col items-end">
                                            <span className="font-bold text-green-600 dark:text-green-400">{fmt(viewing.gross_pay)} {viewing.currency_code}</span>
                                            {hasCurrency2(viewing) && (
                                                <span className="text-xs font-semibold text-green-500 dark:text-green-500/70">{fmt(viewing.gross_pay_2)} {viewing.currency_code_2}</span>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div>
                                <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-2">{t('Deductions')} {hasCurrency2(viewing) && <span className="text-xs text-gray-400">({viewing.currency_code} / {viewing.currency_code_2})</span>}</h4>
                                <div className="space-y-2">
                                    {viewing.items?.filter((i) => i.type === 'deduction').map((item) => (
                                        <div key={item.id} className="flex justify-between text-sm">
                                            <span className="text-gray-600 dark:text-slate-400">{item.name}</span>
                                            <span className="font-medium text-red-600 dark:text-red-400">{fmt(item.amount)} {item.currency_code}</span>
                                        </div>
                                    ))}
                                    {(viewing.tax_amount > 0 || (hasCurrency2(viewing) && viewing.tax_amount_2 > 0)) && (
                                        <div className="flex justify-between text-sm">
                                            <span className="text-gray-600 dark:text-slate-400">{t('Tax')}</span>
                                            <div className="flex flex-col items-end">
                                                {viewing.tax_amount > 0 && (
                                                    <span className="font-medium text-red-600 dark:text-red-400">{fmt(viewing.tax_amount)} {viewing.currency_code}</span>
                                                )}
                                                {hasCurrency2(viewing) && viewing.tax_amount_2 > 0 && (
                                                    <span className="text-xs text-red-500 dark:text-red-500/70">{fmt(viewing.tax_amount_2)} {viewing.currency_code_2}</span>
                                                )}
                                            </div>
                                        </div>
                                    )}
                                    <div className="flex justify-between text-sm pt-2 border-t border-gray-200 dark:border-slate-700">
                                        <span className="font-semibold text-gray-700 dark:text-slate-300">{t('Total Deductions')}</span>
                                        <div className="flex flex-col items-end">
                                            <span className="font-bold text-red-600 dark:text-red-400">{fmt(viewing.total_deductions)} {viewing.currency_code}</span>
                                            {hasCurrency2(viewing) && (
                                                <span className="text-xs font-semibold text-red-500 dark:text-red-500/70">{fmt(viewing.total_deductions_2)} {viewing.currency_code_2}</span>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {/* Net Pay */}
                        <div className="bg-indigo-50 dark:bg-indigo-900/20 rounded-lg p-4 flex justify-between items-center">
                            <span className="text-sm font-semibold text-gray-700 dark:text-slate-300">{t('Net Pay')}</span>
                            <div className="flex flex-col items-end">
                                <span className="text-xl font-bold text-indigo-600 dark:text-indigo-400">{fmt(viewing.net_pay)} {viewing.currency_code}</span>
                                {hasCurrency2(viewing) && (
                                    <span className="text-sm font-semibold text-indigo-500 dark:text-indigo-400/70">{fmt(viewing.net_pay_2)} {viewing.currency_code_2}</span>
                                )}
                            </div>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
