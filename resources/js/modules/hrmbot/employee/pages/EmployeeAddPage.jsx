import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { FormContainer, useIdempotentSubmit, useT } from '../../../../components/shared';
import EmployeeForm from '../components/EmployeeForm';

export default function EmployeeAddPage({ onCancel }) {
    const [saving, setSaving] = useState(false);
    const toast = useToast();
    const t = useT();
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();

    const handleSubmit = (form, profilePictureFile) => guard(async () => {
        setSaving(true);
        try {
            const formData = new FormData();
            Object.keys(form).forEach((key) => {
                // user_id is sent even when empty so clearing the picker
                // unlinks the account server-side.
                if ((form[key] !== '' && form[key] !== null) || key === 'user_id') {
                    formData.append(key, form[key]);
                }
            });
            // client_request_id lets the server collapse retries/double-clicks
            // onto a single row (unique index on company_id + key).
            formData.append('client_request_id', requestId());
            if (profilePictureFile) {
                formData.append('profile_picture', profilePictureFile);
            }
            await axios.post('api/employees', formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            rotateRequestId();
            toast.success(t('Employee created successfully'));
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to create employee'));
        } finally {
            setSaving(false);
        }
    });

    return (
        <FormContainer
            title={t('Add Employee')}
            description={t('Enter the employee\u2019s personal, job, and salary details.')}
            onBack={onCancel}
            backLabel={t('Back to Employees')}
        >
            <EmployeeForm
                onSubmit={handleSubmit}
                onCancel={onCancel}
                loading={saving}
            />
        </FormContainer>
    );
}
