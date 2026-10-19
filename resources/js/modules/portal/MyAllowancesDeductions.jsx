import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { DataTable, useCurrencyFormatter } from '../../components/shared';
import { Gift, MinusCircle } from 'lucide-react';

export default function MyAllowancesDeductions() {
    const [allowances, setAllowances] = useState([]);
    const [deductions, setDeductions] = useState([]);
    const [loading, setLoading] = useState(true);
    const { formatAmount } = useCurrencyFormatter();

    useEffect(() => {
        Promise.all([
            axios.get('api/self/allowances').catch(() => null),
            axios.get('api/self/deductions').catch(() => null),
        ]).then(([al, ded]) => {
            setAllowances(al?.data?.data || []);
            setDeductions(ded?.data?.data || []);
            setLoading(false);
        });
    }, []);

    const fmt = (val) => formatAmount(val);

    const allowanceColumns = [
        { key: 'name', label: 'Allowance', sortable: true, render: (row) => row.allowance?.name || 'Unknown' },
        { key: 'type', label: 'Type', sortable: true, render: (row) => row.allowance?.type || '-' },
        {
            key: 'amount',
            label: 'Amount',
            sortable: true,
            render: (row) => <span className="font-bold text-indigo-600 dark:text-indigo-400">{fmt(row.amount)} {row.currency_code || row.allowance?.currency_code || ''}</span>,
        },
        { key: 'start_date', label: 'Start Date', sortable: true, render: (row) => row.start_date || 'N/A' },
        { key: 'end_date', label: 'End Date', sortable: true, render: (row) => row.end_date || 'Ongoing' },
    ];

    const deductionColumns = [
        { key: 'name', label: 'Deduction', sortable: true, render: (row) => row.deduction?.name || 'Unknown' },
        { key: 'type', label: 'Type', sortable: true, render: (row) => row.deduction?.type || '-' },
        {
            key: 'amount',
            label: 'Amount',
            sortable: true,
            render: (row) => <span className="font-bold text-rose-600 dark:text-rose-400">{fmt(row.amount)} {row.currency_code || row.deduction?.currency_code || ''}</span>,
        },
        { key: 'start_date', label: 'Start Date', sortable: true, render: (row) => row.start_date || 'N/A' },
        { key: 'end_date', label: 'End Date', sortable: true, render: (row) => row.end_date || 'Ongoing' },
    ];

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">My Allowances & Deductions</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">View your assigned allowances and deductions.</p>
            </div>

            {loading ? (
                <div className="text-center py-12 text-gray-400">Loading...</div>
            ) : (
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <DataTable
                        title="My Allowances"
                        columns={allowanceColumns}
                        data={allowances}
                        loading={loading}
                        exportFilename="my-allowances"
                    />
                    <DataTable
                        title="My Deductions"
                        columns={deductionColumns}
                        data={deductions}
                        loading={loading}
                        exportFilename="my-deductions"
                    />
                </div>
            )}
        </div>
    );
}
