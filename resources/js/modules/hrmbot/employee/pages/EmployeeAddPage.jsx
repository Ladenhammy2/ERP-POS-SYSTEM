import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { FormContainer, useIdempotentSubmit } from '../../../../components/shared';
import EmployeeForm from '../components/EmployeeForm';

export default function EmployeeAddPage({ onCancel }) {
    const [saving, setSaving] = useState(false);
    const toast = useToast();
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
            toast.success('Employee created successfully');
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to create employee');
        } finally {
            setSaving(false);
        }
    });

    return (
        <FormContainer
            title="Add Employee"
            description="Enter the employee's personal, job, and salary details."
            onBack={onCancel}
            backLabel="Back to Employees"
        >
            <EmployeeForm
                onSubmit={handleSubmit}
                onCancel={onCancel}
                loading={saving}
            />
        </FormContainer>
    );
}
