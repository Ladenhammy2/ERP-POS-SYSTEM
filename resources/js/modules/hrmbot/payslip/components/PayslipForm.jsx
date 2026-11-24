import React, { useState, useEffect } from 'react';
import axios from 'axios';
import { FormSection, FormLabel, useCurrencyFormatter, useCompanySettings, AsyncSelect, DateChooser, useT } from '../../../../components/shared';
import { useEnabledModules } from '../../../../navigation/enabledModules';
import { Plus, Trash2 } from 'lucide-react';

export default function PayslipForm({ payslip, onSubmit, onCancel, loading }) {
    const t = useT();
    const { toFixed } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const defaultCurrencyCode = settings?.default_currency_code || 'USD';
    const [form, setForm] = useState({
        employee_id: '',
        payroll_period_id: '',
        basic_salary: '',
        currency_code: defaultCurrencyCode,
        basic_salary_2: '',
        currency_code_2: '',
        tax_amount: '',
        tax_amount_2: '',
        pay_date: '',
        payment_method: 'bank_transfer',
        payment_account_id: '',
        status: 'draft',
        notes: '',
    });
    const [items, setItems] = useState([]);
    const [skippedCurrency, setSkippedCurrency] = useState([]);
    const [selectedEmployee, setSelectedEmployee] = useState(null);
    const [paymentAccounts, setPaymentAccounts] = useState([]);
    const enabledModules = useEnabledModules();
    const accountingEnabled = enabledModules?.includes('Accounting') ?? false;

    useEffect(() => {
        if (accountingEnabled) {
            axios.get('accounting/api/payment-accounts')
                .then((res) => setPaymentAccounts(res.data.data || []))
                .catch(() => setPaymentAccounts([]));
        }
    }, [accountingEnabled]);

    useEffect(() => {
        setSelectedEmployee(payslip?.employee || null);
        if (payslip) {
            setForm({
                employee_id: String(payslip.employee_id || ''),
                payroll_period_id: String(payslip.payroll_period_id || ''),
                basic_salary: payslip.basic_salary || '',
                currency_code: payslip.currency_code || defaultCurrencyCode,
                basic_salary_2: payslip.basic_salary_2 || '',
                currency_code_2: payslip.currency_code_2 || '',
                tax_amount: payslip.tax_amount || '',
                tax_amount_2: payslip.tax_amount_2 || '',
                pay_date: payslip.pay_date || '',
                payment_method: payslip.payment_method || 'bank_transfer',
                payment_account_id: payslip.payment_account_id || '',
                status: payslip.status || 'draft',
                notes: payslip.notes || '',
            });
            setItems((payslip.items || []).map((it) => ({
                id: it.id,
                type: it.type,
                name: it.name,
                amount: it.amount,
                currency_code: it.currency_code || payslip.currency_code || defaultCurrencyCode,
                is_manual: !!it.is_manual,
            })));
        } else {
            setForm({
                employee_id: '',
                payroll_period_id: '',
                basic_salary: '',
                currency_code: defaultCurrencyCode,
                basic_salary_2: '',
                currency_code_2: '',
                tax_amount: '',
                tax_amount_2: '',
                pay_date: '',
                payment_method: 'bank_transfer',
                payment_account_id: '',
                status: 'draft',
                notes: '',
            });
            setItems([]);
        }
    }, [payslip, defaultCurrencyCode]);

    const handleEmployeeChange = async (empId) => {
        setSelectedEmployee(null);
        setForm((prev) => ({
            ...prev,
            employee_id: empId,
        }));
        if (!empId) return;

        try {
            const res = await axios.get(`api/employees/${empId}`);
            const emp = res.data.data;
            setSelectedEmployee(emp || null);
            setForm((prev) => ({
                ...prev,
                basic_salary: emp ? emp.salary_1 : '',
                currency_code: emp ? (emp.currency_1 || defaultCurrencyCode) : defaultCurrencyCode,
                basic_salary_2: emp ? (emp.salary_2 || '') : '',
                currency_code_2: emp ? (emp.currency_2 || '') : '',
            }));
            loadEmployeeAllowances(empId, form.payroll_period_id, emp);
            checkDuplicate(empId, form.payroll_period_id);
        } catch {
            // keep defaults
        }
    };

    const loadEmployeeAllowances = async (empId, periodId, employee = null) => {
        if (!empId || !periodId || payslip) return;

        let emp = employee || selectedEmployee;
        let period;
        try {
            const [periodRes, employeeRes] = await Promise.all([
                axios.get(`api/payroll-periods/${periodId}/lookup`),
                emp ? Promise.resolve({ data: { data: emp } }) : axios.get(`api/employees/${empId}`),
            ]);
            period = periodRes.data.data;
            emp = emp || employeeRes.data.data;
        } catch {
            return;
        }
        if (!period || !emp) return;
        setSelectedEmployee(emp);

        const periodStart = period.start_date;
        const periodEnd = period.end_date;

        try {
            const [allowanceRes, deductionRes] = await Promise.all([
                axios.get(`api/employee-allowances/employee/${empId}`),
                axios.get(`api/employee-deductions/employee/${empId}`),
            ]);

            const empAllowances = allowanceRes.data.data || [];
            const empDeductions = deductionRes.data.data || [];
            const cur1 = emp.currency_1 || defaultCurrencyCode;
            const cur2 = emp.currency_2 || '';
            const validCurrencies = [cur1, cur2].filter(Boolean);

            const filterByPeriod = (ea) => {
                const allowStart = ea.start_date;
                const allowEnd = ea.end_date;
                if (allowStart && allowStart > periodEnd) return false;
                if (allowEnd && allowEnd < periodStart) return false;
                return true;
            };

            const basic = parseFloat(emp.salary_1) || 0;
            const noOverride = (ea) => ea.amount === null || ea.amount === undefined || ea.amount === '';
            const isPct = (item) => item?.type === 'percentage';

            const calcAmount = (ea, item, base) => {
                let amount = ea.amount;
                if (amount === null || amount === undefined || amount === '') {
                    if (item?.type === 'fixed') {
                        amount = item.amount;
                    } else if (isPct(item)) {
                        amount = base * (parseFloat(item.percentage) / 100);
                    } else {
                        amount = 0;
                    }
                }
                return amount;
            };

            // Mirror the server: 'gross_salary' percentage items compute on
            // basic + all earlier-resolved primary-currency allowances —
            // deferred to a second pass so ordering never matters.
            let grossBase = basic;
            const deferredGross = [];
            const allowanceItems = [];
            const skippedItems = [];
            empAllowances
                .filter((ea) => {
                    const currency = ea.currency_code || ea.allowance?.currency_code;
                    if (!validCurrencies.includes(currency)) {
                        if (filterByPeriod(ea)) {
                            skippedItems.push({ kind: 'allowance', name: ea.allowance?.name || t('Allowance'), currency_code: currency });
                        }
                        return false;
                    }
                    return filterByPeriod(ea);
                })
                .forEach((ea) => {
                    const item = ea.allowance;
                    const currency = ea.currency_code || item?.currency_code || cur1;
                    if (noOverride(ea) && isPct(item) && item?.calculation_base === 'gross_salary') {
                        deferredGross.push({ ea, item, currency });
                        return;
                    }
                    const amount = calcAmount(ea, item, basic);
                    if (currency === cur1) grossBase += parseFloat(amount) || 0;
                    allowanceItems.push({
                        type: 'allowance',
                        name: item?.name || t('Allowance'),
                        amount: toFixed(amount),
                        currency_code: currency,
                        is_manual: false,
                    });
                });
            deferredGross.forEach(({ item, currency }) => {
                allowanceItems.push({
                    type: 'allowance',
                    name: item?.name || t('Allowance'),
                    amount: toFixed(grossBase * (parseFloat(item.percentage) / 100)),
                    currency_code: currency,
                    is_manual: false,
                });
            });

            const deductionItems = empDeductions
                .filter((ed) => {
                    const currency = ed.currency_code || ed.deduction?.currency_code;
                    if (!validCurrencies.includes(currency)) {
                        if (filterByPeriod(ed)) {
                            skippedItems.push({ kind: 'deduction', name: ed.deduction?.name || t('Deduction'), currency_code: currency });
                        }
                        return false;
                    }
                    return filterByPeriod(ed);
                })
                .map((ed) => {
                    const item = ed.deduction;
                    const base = item?.calculation_base === 'gross_salary' ? grossBase : basic;
                    return {
                        type: 'deduction',
                        name: item?.name || t('Deduction'),
                        amount: toFixed(calcAmount(ed, item, base)),
                        currency_code: ed.currency_code || item?.currency_code || cur1,
                        is_manual: false,
                    };
                });

            // Surface assignments dropped by the currency gate — a known
            // allowance must never vanish silently (fix: employee's
            // currency_2 or the assignment's currency override).
            setSkippedCurrency(skippedItems);

            // Replace the auto-loaded rows only — rows the user added by
            // hand (is_manual) survive a re-autofill.
            setItems((prev) => [
                ...prev.filter((it) => (it.type !== 'allowance' && it.type !== 'deduction') || it.is_manual),
                ...allowanceItems,
                ...deductionItems,
            ]);
        } catch (err) {
            console.error('Failed to load employee allowances/deductions', err);
        }
    };

    const [duplicateWarning, setDuplicateWarning] = useState(false);

    const handleChange = (e) => {
        const { name, value } = e.target;
        setForm((prev) => ({ ...prev, [name]: value }));

        // When payroll period changes, auto-load allowances if employee is already selected
        if (name === 'payroll_period_id' && value) {
            loadEmployeeAllowances(form.employee_id, value);
            checkDuplicate(form.employee_id, value);
        }
    };

    const checkDuplicate = async (empId, periodId) => {
        if (!empId || !periodId || payslip) {
            setDuplicateWarning(false);
            return;
        }
        try {
            const res = await axios.get('api/payslips', {
                params: { employee_id: empId, payroll_period_id: periodId, per_page: 1 },
            });
            const exists = (res.data.total ?? (res.data.data || []).length) > 0;
            setDuplicateWarning(exists);
        } catch {
            setDuplicateWarning(false);
        }
    };

    const addItem = (type) => {
        setItems((prev) => [...prev, {
            type,
            name: '',
            amount: '',
            currency_code: form.currency_code || defaultCurrencyCode,
            is_manual: true,
        }]);
    };

    const updateItem = (index, field, value) => {
        setItems((prev) => prev.map((it, i) => (i === index ? { ...it, [field]: value } : it)));
    };

    const removeItem = (index) => {
        setItems((prev) => prev.filter((_, i) => i !== index));
    };

    const cur1 = form.currency_code || defaultCurrencyCode;
    const cur2 = form.currency_code_2 || '';
    const hasCur2 = !!cur2;

    const basicSalary1 = parseFloat(form.basic_salary) || 0;
    const basicSalary2 = parseFloat(form.basic_salary_2) || 0;
    const taxAmount1 = parseFloat(form.tax_amount) || 0;
    const taxAmount2 = parseFloat(form.tax_amount_2) || 0;

    const totalAllowances1 = items
        .filter((it) => it.type === 'allowance' && it.currency_code === cur1)
        .reduce((sum, it) => sum + (parseFloat(it.amount) || 0), 0);
    const totalAllowances2 = hasCur2 ? items
        .filter((it) => it.type === 'allowance' && it.currency_code === cur2)
        .reduce((sum, it) => sum + (parseFloat(it.amount) || 0), 0) : 0;

    const totalDeductions1 = items
        .filter((it) => it.type === 'deduction' && it.currency_code === cur1)
        .reduce((sum, it) => sum + (parseFloat(it.amount) || 0), 0);
    const totalDeductions2 = hasCur2 ? items
        .filter((it) => it.type === 'deduction' && it.currency_code === cur2)
        .reduce((sum, it) => sum + (parseFloat(it.amount) || 0), 0) : 0;

    const grossPay1 = basicSalary1 + totalAllowances1;
    const grossPay2 = basicSalary2 + totalAllowances2;
    const netPay1 = grossPay1 - totalDeductions1 - taxAmount1;
    const netPay2 = grossPay2 - totalDeductions2 - taxAmount2;

    const handleSubmit = (e) => {
        e.preventDefault();
        if (duplicateWarning) return;
        const payload = {
            ...form,
            payment_account_id: form.payment_account_id || null,
            basic_salary: basicSalary1,
            basic_salary_2: basicSalary2,
            tax_amount: taxAmount1,
            tax_amount_2: taxAmount2,
            items: items.filter((it) => it.name && it.amount),
        };
        onSubmit?.(payload);
    };

    const inputClass = 'w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none';
    const labelClass = 'block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1';
    const currencyOptions = [cur1, cur2].filter(Boolean);

    return (
        <form onSubmit={handleSubmit} className="space-y-6">
            {/* Employee & Period */}
            <FormSection title={t('Employee & Period')}>
                <div>
                    <FormLabel className={labelClass}>Employee *</FormLabel>
                    <AsyncSelect
                        value={form.employee_id}
                        onChange={(val) => handleEmployeeChange(val)}
                        endpoint="api/employees/search"
                        resolveEndpoint={(id) => `api/employees/${id}/lookup`}
                        valueKey="id"
                        itemLabel={(emp) => `${emp.first_name || ''} ${emp.last_name || ''}`.trim() || `#${emp.id}`}
                        itemSublabel={(emp) => emp.employee_code || emp.employee_number || emp.email || null}
                        placeholder={t('Select an employee')}
                    />
                </div>
                <div>
                    <FormLabel className={labelClass}>Payroll Period *</FormLabel>
                    <AsyncSelect
                        value={form.payroll_period_id}
                        onChange={(val) => {
                            setForm((prev) => ({ ...prev, payroll_period_id: val }));
                            if (val) {
                                loadEmployeeAllowances(form.employee_id, val);
                                checkDuplicate(form.employee_id, val);
                            }
                        }}
                        endpoint="api/payroll-periods/search"
                        resolveEndpoint={(id) => `api/payroll-periods/${id}/lookup`}
                        valueKey="id"
                        itemLabel={(p) => p.name || `#${p.id}`}
                        itemSublabel={(p) => [p.start_date, p.end_date].filter(Boolean).join(' → ') || null}
                        placeholder={t('Select a period')}
                        required
                    />
                    {duplicateWarning && (
                        <p className="mt-1.5 text-xs text-red-600 dark:text-red-400 font-medium">
                            {t('A payslip already exists for this employee in the selected period. You cannot create a duplicate.')}
                        </p>
                    )}
                </div>
            </FormSection>

            {/* Primary & Secondary Salary — side by side */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <FormSection title={t('Primary Salary ({cur})', { cur: cur1 })}>
                    <div>
                        <FormLabel className={labelClass}>Basic Salary *</FormLabel>
                        <input
                            name="basic_salary"
                            type="number"
                            step="0.01"
                            value={form.basic_salary}
                            onChange={handleChange}
                            required
                            readOnly
                            className={`${inputClass} bg-slate-100 dark:bg-slate-800 cursor-not-allowed`}
                        />
                    </div>
                    <div>
                        <FormLabel className={labelClass}>Currency *</FormLabel>
                        <input
                            name="currency_code"
                            type="text"
                            maxLength={3}
                            value={form.currency_code}
                            onChange={handleChange}
                            required
                            readOnly
                            className={`${inputClass} bg-slate-100 dark:bg-slate-800 cursor-not-allowed`}
                        />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel className={labelClass}>{t('Tax Amount')}</FormLabel>
                        <input
                            name="tax_amount"
                            type="number"
                            step="0.01"
                            value={form.tax_amount}
                            onChange={handleChange}
                            className={inputClass}
                        />
                    </div>
                </FormSection>

                <FormSection title={t('Secondary Salary (optional)')}>
                    <div>
                        <FormLabel className={labelClass}>Basic Salary (2)</FormLabel>
                        <input
                            name="basic_salary_2"
                            type="number"
                            step="0.01"
                            value={form.basic_salary_2}
                            onChange={handleChange}
                            readOnly
                            className={`${inputClass} bg-slate-100 dark:bg-slate-800 cursor-not-allowed`}
                        />
                    </div>
                    <div>
                        <FormLabel className={labelClass}>Currency (2)</FormLabel>
                        <input
                            name="currency_code_2"
                            type="text"
                            maxLength={3}
                            value={form.currency_code_2}
                            onChange={handleChange}
                            placeholder={t('e.g. EUR')}
                            readOnly
                            className={`${inputClass} bg-slate-100 dark:bg-slate-800 cursor-not-allowed`}
                        />
                    </div>
                    {hasCur2 && (
                        <div className="sm:col-span-2">
                            <FormLabel className={labelClass}>Tax Amount ({cur2})</FormLabel>
                            <input
                                name="tax_amount_2"
                                type="number"
                                step="0.01"
                                value={form.tax_amount_2}
                                onChange={handleChange}
                                className={inputClass}
                            />
                        </div>
                    )}
                </FormSection>
            </div>

            {/* Allowances & Deductions — side by side */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <FormSection title={t('Allowances')} columns={1}>
                    <div className="sm:col-span-full">
                        <div className="flex items-center justify-between mb-3">
                            <p className="text-xs text-slate-500 dark:text-slate-400">{t('Add allowance line items. Rows marked manual survive Regenerate.')}</p>
                            <button
                                type="button"
                                onClick={() => addItem('allowance')}
                                className="inline-flex items-center gap-1 text-xs text-indigo-600 dark:text-indigo-400 hover:underline"
                            >
                                <Plus className="w-3 h-3" /> {t('Add Allowance')}
                            </button>
                        </div>
                        {items.filter((it) => it.type === 'allowance').length === 0 && (
                            <p className="text-xs text-slate-400 dark:text-slate-500">{t('No allowances added.')}</p>
                        )}
                        {skippedCurrency.some((s) => s.kind === 'allowance') && (
                            <p className="mb-2 text-xs text-amber-600 dark:text-amber-400 font-medium">
                                {t("Skipped — currency doesn't match the payslip currencies ({cur})", { cur: [cur1, cur2].filter(Boolean).join(' / ') })}: {skippedCurrency.filter((s) => s.kind === 'allowance').map((s) => `${s.name} (${s.currency_code})`).join(', ')}. {t("Check the employee's secondary currency or the assignment's currency override.")}
                            </p>
                        )}
                        <div className="space-y-2">
                            {items.map((item, index) => item.type === 'allowance' && (
                                <div key={index} className="flex items-center gap-2">
                                    <input
                                        type="text"
                                        placeholder={t('Name (e.g. Housing)')}
                                        value={item.name}
                                        onChange={(e) => updateItem(index, 'name', e.target.value)}
                                        className="flex-1 px-3 py-1.5 text-sm border border-slate-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 outline-none focus:ring-2 focus:ring-indigo-500"
                                    />
                                    <select
                                        value={item.currency_code}
                                        onChange={(e) => updateItem(index, 'currency_code', e.target.value)}
                                        className="w-20 px-2 py-1.5 text-sm border border-slate-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 outline-none focus:ring-2 focus:ring-indigo-500"
                                    >
                                        {currencyOptions.map((c) => (
                                            <option key={c} value={c}>{c}</option>
                                        ))}
                                    </select>
                                    <input
                                        type="number"
                                        step="0.01"
                                        placeholder={t('Amount')}
                                        value={item.amount}
                                        onChange={(e) => updateItem(index, 'amount', e.target.value)}
                                        className="w-24 px-3 py-1.5 text-sm border border-slate-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 outline-none focus:ring-2 focus:ring-indigo-500"
                                    />
                                    {item.is_manual && (
                                        <span className="text-[10px] font-medium text-slate-400 dark:text-slate-500 whitespace-nowrap" title={t('Manually added — survives Regenerate')}>{t('manual')}</span>
                                    )}
                                    <button
                                        type="button"
                                        onClick={() => removeItem(index)}
                                        className="p-1.5 text-red-500 hover:bg-red-50 dark:hover:bg-red-900/30 rounded"
                                    >
                                        <Trash2 className="w-4 h-4" />
                                    </button>
                                </div>
                            ))}
                        </div>
                    </div>
                </FormSection>

                <FormSection title={t('Deductions')} columns={1}>
                    <div className="sm:col-span-full">
                        <div className="flex items-center justify-between mb-3">
                            <p className="text-xs text-slate-500 dark:text-slate-400">{t('Add deduction line items. Rows marked manual survive Regenerate.')}</p>
                            <button
                                type="button"
                                onClick={() => addItem('deduction')}
                                className="inline-flex items-center gap-1 text-xs text-indigo-600 dark:text-indigo-400 hover:underline"
                            >
                                <Plus className="w-3 h-3" /> {t('Add Deduction')}
                            </button>
                        </div>
                        {items.filter((it) => it.type === 'deduction').length === 0 && (
                            <p className="text-xs text-slate-400 dark:text-slate-500">{t('No deductions added.')}</p>
                        )}
                        {skippedCurrency.some((s) => s.kind === 'deduction') && (
                            <p className="mb-2 text-xs text-amber-600 dark:text-amber-400 font-medium">
                                {t("Skipped — currency doesn't match the payslip currencies ({cur})", { cur: [cur1, cur2].filter(Boolean).join(' / ') })}: {skippedCurrency.filter((s) => s.kind === 'deduction').map((s) => `${s.name} (${s.currency_code})`).join(', ')}. {t("Check the employee's secondary currency or the assignment's currency override.")}
                            </p>
                        )}
                        <div className="space-y-2">
                            {items.map((item, index) => item.type === 'deduction' && (
                                <div key={index} className="flex items-center gap-2">
                                    <input
                                        type="text"
                                        placeholder={t('Name (e.g. Pension)')}
                                        value={item.name}
                                        onChange={(e) => updateItem(index, 'name', e.target.value)}
                                        className="flex-1 px-3 py-1.5 text-sm border border-slate-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 outline-none focus:ring-2 focus:ring-indigo-500"
                                    />
                                    <select
                                        value={item.currency_code}
                                        onChange={(e) => updateItem(index, 'currency_code', e.target.value)}
                                        className="w-20 px-2 py-1.5 text-sm border border-slate-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 outline-none focus:ring-2 focus:ring-indigo-500"
                                    >
                                        {currencyOptions.map((c) => (
                                            <option key={c} value={c}>{c}</option>
                                        ))}
                                    </select>
                                    <input
                                        type="number"
                                        step="0.01"
                                        placeholder={t('Amount')}
                                        value={item.amount}
                                        onChange={(e) => updateItem(index, 'amount', e.target.value)}
                                        className="w-24 px-3 py-1.5 text-sm border border-slate-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 outline-none focus:ring-2 focus:ring-indigo-500"
                                    />
                                    {item.is_manual && (
                                        <span className="text-[10px] font-medium text-slate-400 dark:text-slate-500 whitespace-nowrap" title={t('Manually added — survives Regenerate')}>{t('manual')}</span>
                                    )}
                                    <button
                                        type="button"
                                        onClick={() => removeItem(index)}
                                        className="p-1.5 text-red-500 hover:bg-red-50 dark:hover:bg-red-900/30 rounded"
                                    >
                                        <Trash2 className="w-4 h-4" />
                                    </button>
                                </div>
                            ))}
                        </div>
                    </div>
                </FormSection>
            </div>

            {/* Payment Details */}
            <FormSection title={t('Payment Details')}>
                <div>
                    <FormLabel className={labelClass}>{t('Pay Date')}</FormLabel>
                    <DateChooser
                        name="pay_date"
                        value={form.pay_date}
                        onChange={(value) => handleChange({ target: { name: 'pay_date', value } })}
                        buttonClassName={inputClass}
                    />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Payment Method')}</FormLabel>
                    <select
                        name="payment_method"
                        value={form.payment_method}
                        onChange={handleChange}
                        className={inputClass}
                    >
                        <option value="bank_transfer">{t('Bank Transfer')}</option>
                        <option value="cash">{t('Cash')}</option>
                        <option value="cheque">{t('Cheque')}</option>
                        <option value="mobile_money">{t('Mobile Money')}</option>
                    </select>
                </div>
                {paymentAccounts.length > 0 && (
                    <div>
                        <FormLabel className={labelClass}>{t('Pay From Account')}</FormLabel>
                        <select
                            name="payment_account_id"
                            value={form.payment_account_id}
                            onChange={handleChange}
                            className={inputClass}
                        >
                            <option value="">{t('Auto — from payment method')}</option>
                            {paymentAccounts.map((a) => (
                                <option key={a.id} value={a.id}>{a.account_number} — {a.name}</option>
                            ))}
                        </select>
                    </div>
                )}
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>{t('Notes')}</FormLabel>
                    <textarea
                        name="notes"
                        value={form.notes}
                        onChange={handleChange}
                        rows={2}
                        className={inputClass}
                    />
                </div>
            </FormSection>

            {/* Summary */}
            <FormSection title={t('Summary')} columns={hasCur2 ? 2 : 1}>
                <div className={hasCur2 ? 'border-r border-slate-200 dark:border-slate-700 pr-4' : ''}>
                    <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-2">{cur1}</h4>
                    <div className="space-y-1.5">
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-600 dark:text-slate-400">{t('Basic Salary')}</span>
                            <span className="font-medium text-slate-900 dark:text-slate-100">{toFixed(basicSalary1)}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-600 dark:text-slate-400">{t('Allowances')}</span>
                            <span className="font-medium text-green-600 dark:text-green-400">+{toFixed(totalAllowances1)}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-600 dark:text-slate-400">{t('Gross Pay')}</span>
                            <span className="font-semibold text-slate-900 dark:text-slate-100">{toFixed(grossPay1)}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-600 dark:text-slate-400">{t('Deductions')}</span>
                            <span className="font-medium text-red-600 dark:text-red-400">-{toFixed(totalDeductions1)}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-600 dark:text-slate-400">{t('Tax')}</span>
                            <span className="font-medium text-red-600 dark:text-red-400">-{toFixed(taxAmount1)}</span>
                        </div>
                        <div className="border-t border-slate-200 dark:border-slate-700 pt-1.5 flex justify-between text-base">
                            <span className="font-bold text-slate-900 dark:text-white">{t('Net Pay')}</span>
                            <span className="font-bold text-indigo-600 dark:text-indigo-400">{toFixed(netPay1)} {cur1}</span>
                        </div>
                    </div>
                </div>

                {hasCur2 && (
                    <div>
                        <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-2">{cur2}</h4>
                        <div className="space-y-1.5">
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-600 dark:text-slate-400">{t('Basic Salary')}</span>
                                <span className="font-medium text-slate-900 dark:text-slate-100">{toFixed(basicSalary2)}</span>
                            </div>
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-600 dark:text-slate-400">{t('Allowances')}</span>
                                <span className="font-medium text-green-600 dark:text-green-400">+{toFixed(totalAllowances2)}</span>
                            </div>
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-600 dark:text-slate-400">{t('Gross Pay')}</span>
                                <span className="font-semibold text-slate-900 dark:text-slate-100">{toFixed(grossPay2)}</span>
                            </div>
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-600 dark:text-slate-400">{t('Deductions')}</span>
                                <span className="font-medium text-red-600 dark:text-red-400">-{toFixed(totalDeductions2)}</span>
                            </div>
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-600 dark:text-slate-400">{t('Tax')}</span>
                                <span className="font-medium text-red-600 dark:text-red-400">-{toFixed(taxAmount2)}</span>
                            </div>
                            <div className="border-t border-slate-200 dark:border-slate-700 pt-1.5 flex justify-between text-base">
                                <span className="font-bold text-slate-900 dark:text-white">{t('Net Pay')}</span>
                                <span className="font-bold text-indigo-600 dark:text-indigo-400">{toFixed(netPay2)} {cur2}</span>
                            </div>
                        </div>
                    </div>
                )}
            </FormSection>

            {/* Actions */}
            <div className="flex justify-end gap-3 pt-2">
                <button
                    type="button"
                    onClick={onCancel}
                    className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                >
                    {t('Cancel')}
                </button>
                <button
                    type="submit"
                    disabled={loading}
                    className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition"
                >
                    {loading ? t('Saving...') : payslip ? t('Update Payslip') : t('Create Payslip')}
                </button>
            </div>
        </form>
    );
}
