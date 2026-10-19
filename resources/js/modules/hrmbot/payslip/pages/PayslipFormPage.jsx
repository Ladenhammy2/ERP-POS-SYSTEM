import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { FormContainer } from '../../../../components/shared';
import PayslipForm from '../components/PayslipForm';

export default function PayslipFormPage({ payslipId, onCancel }) {
    const [payslip, setPayslip] = useState(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const toast = useToast();

    const fetchPayslip = async () => {
        if (!payslipId) return;
        try {
            const res = await axios.get(`api/payslips/${payslipId}/edit`);
            setPayslip(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to load payslip');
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
                toast.success('Payslip updated successfully');
            } else {
                await axios.post('api/payslips', formData);
                toast.success('Payslip created successfully');
            }
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save payslip');
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={payslipId ? 'Edit Payslip' : 'Add Payslip'}
            description={payslipId ? 'Update the payslip details.' : 'Generate a new payslip for an employee.'}
            onBack={onCancel}
            backLabel="Back to Payslips"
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
