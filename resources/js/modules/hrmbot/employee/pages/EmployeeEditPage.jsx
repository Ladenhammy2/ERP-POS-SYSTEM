import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { FormContainer, useT } from '../../../../components/shared';
import EmployeeForm from '../components/EmployeeForm';

export default function EmployeeEditPage({ employeeId, onCancel }) {
    const [employee, setEmployee] = useState(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const toast = useToast();
    const t = useT();

    const fetchEmployee = async () => {
        try {
            const res = await axios.get(`api/employees/${employeeId}`);
            setEmployee(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to load employee'));
        }
    };

    useEffect(() => {
        setLoading(true);
        fetchEmployee().finally(() => setLoading(false));
    }, [employeeId]);

    const handleSubmit = async (form, profilePictureFile) => {
        setSaving(true);
        try {
            const formData = new FormData();
            formData.append('_method', 'PUT');
            Object.keys(form).forEach((key) => {
                // user_id is sent even when empty so clearing the picker
                // unlinks the account server-side.
                if ((form[key] !== '' && form[key] !== null) || key === 'user_id') {
                    formData.append(key, form[key]);
                }
            });
            if (profilePictureFile) {
                formData.append('profile_picture', profilePictureFile);
            }
            await axios.post(`api/employees/${employeeId}`, formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            toast.success(t('Employee updated successfully'));
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to update employee'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={t('Edit Employee')}
            description={t('Update the employee\u2019s details.')}
            onBack={onCancel}
            backLabel={t('Back to Employees')}
            loading={loading || !employee}
        >
            <EmployeeForm
                employee={employee}
                onSubmit={handleSubmit}
                onCancel={onCancel}
                loading={saving}
            />
        </FormContainer>
    );
}
