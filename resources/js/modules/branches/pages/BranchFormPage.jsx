import React, { useState } from 'react';
import axios from 'axios';
import { useToast, FormContainer } from '../../../components/shared';
import BranchForm from '../components/BranchForm';

export default function BranchFormPage({ editing, onBack }) {
    const [saving, setSaving] = useState(false);
    const toast = useToast();

    const handleSubmit = async (formData) => {
        setSaving(true);
        try {
            if (editing) {
                await axios.put(`api/branches/${editing.id}`, formData);
                toast.success('Branch updated successfully');
            } else {
                await axios.post('api/branches', formData);
                toast.success('Branch created successfully');
            }
            onBack();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save branch');
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={editing ? 'Edit Branch' : 'Add Branch'}
            description={editing ? `Editing "${editing.name}"` : 'Create a new branch for your company.'}
            onBack={onBack}
            backLabel="Back to Branches"
        >
            <BranchForm
                branch={editing}
                onSubmit={handleSubmit}
                onCancel={onBack}
                loading={saving}
            />
        </FormContainer>
    );
}
