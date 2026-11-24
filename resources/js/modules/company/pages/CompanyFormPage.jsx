import React, { useState } from 'react';
import axios from 'axios';
import { useToast, FormContainer, useCompanySettings, useT } from '../../../components/shared';
import CompanyForm from '../components/CompanyForm';

export default function CompanyFormPage({ editing, onBack, user }) {
    const [saving, setSaving] = useState(false);
    const toast = useToast();
    const t = useT();
    const { refresh } = useCompanySettings();

    const handleSubmit = async (formData) => {
        setSaving(true);
        try {
            if (editing) {
                // Multipart needs POST, but `POST api/companies/{id}` maps
                // to `companies.create` (platform-reserved) — spoof PUT so
                // the edit lands on `companies.edit`, which members hold.
                formData.append('_method', 'PUT');
                await axios.post(`api/companies/${editing.id}`, formData, {
                    headers: { 'Content-Type': 'multipart/form-data' },
                });
                toast.success(t('Company updated successfully'));
                await refresh(); // re-pull date_format/timezone so pages re-render immediately
            } else {
                await axios.post('api/companies', formData, {
                    headers: { 'Content-Type': 'multipart/form-data' },
                });
                toast.success(t('Company created successfully'));
            }
            onBack();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save company'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={editing ? t('Edit Company') : t('Add Company')}
            description={editing ? t('Editing "{name}"', { name: editing.name }) : t('Create a new tenant business.')}
            onBack={onBack}
            backLabel={t('Back to Companies')}
        >
            <CompanyForm
                company={editing}
                onSubmit={handleSubmit}
                onCancel={onBack}
                loading={saving}
                user={user}
            />
        </FormContainer>
    );
}
