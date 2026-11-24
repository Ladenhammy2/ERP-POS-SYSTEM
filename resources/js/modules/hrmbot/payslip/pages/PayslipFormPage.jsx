import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { FormContainer, useT } from '../../../../components/shared';
import PayslipForm from '../components/PayslipForm';

export default function PayslipFormPage({ payslipId, onCancel }) {
    const [payslip, setPayslip] = useState(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const toast = useToast();
    const t = useT();

    const fetchPayslip = async () => {
        if (!payslipId) return;
        try {
            const res = await axios.get(`api/payslips/${payslipId}/edit`);
            setPayslip(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to load payslip'));
        }
    };

    const loadData = async () => {
        setLoading(true);
        if (payslipId) await fetchPayslip();
        setLoading(false);
    };

    useEffect(() => {
        loadData();
    }, [payslipId]);

    const handleSubmit = async (formData) => {
        setSaving(true);
        try {
            if (payslipId) {
                await axios.put(`api/payslips/${payslipId}`, formData);
                toast.success(t('Payslip updated successfully'));
            } else {
                await axios.post('api/payslips', formData);
                toast.success(t('Payslip created successfully'));
            }
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save payslip'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={payslipId ? t('Edit Payslip') : t('Add Payslip')}
            description={payslipId ? t('Update the payslip details.') : t('Generate a new payslip for an employee.')}
            onBack={onCancel}
            backLabel={t('Back to Payslips')}
            loading={payslipId ? (loading || !payslip) : loading}
        >
            <PayslipForm
                payslip={payslip}
                payrollPeriods={[]}
                onSubmit={handleSubmit}
                onCancel={onCancel}
                loading={saving}
            />
        </FormContainer>
    );
}
