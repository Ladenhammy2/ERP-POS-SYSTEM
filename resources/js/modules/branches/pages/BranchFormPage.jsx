import React, { useState } from 'react';
import axios from 'axios';
import { useToast, FormContainer, useT } from '../../../components/shared';
import BranchForm from '../components/BranchForm';

export default function BranchFormPage({ editing, onBack }) {
    const [saving, setSaving] = useState(false);
    const toast = useToast();
    const t = useT();

    const handleSubmit = async (formData) => {
        setSaving(true);
        try {
            if (editing) {
                await axios.put(`api/branches/${editing.id}`, formData);
                toast.success(t('Branch updated successfully'));
            } else {
                await axios.post('api/branches', formData);
                toast.success(t('Branch created successfully'));
            }
            onBack();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save branch'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={editing ? t('Edit Branch') : t('Add Branch')}
            description={editing ? t('Editing "{name}"', { name: editing.name }) : t('Create a new branch for your company.')}
            onBack={onBack}
            backLabel={t('Back to Branches')}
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
