import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast, FormContainer, useT } from '../../../components/shared';
import CompanyForm from '../../company/components/CompanyForm';

export default function SettingsPage({ user, readOnly = false }) {
    const [company, setCompany] = useState(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const toast = useToast();
    const t = useT();

    const fetchCompany = async () => {
        setLoading(true);
        try {
            const res = await axios.get('api/company/current');
            setCompany(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to load company profile'));
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchCompany();
    }, []);

    const handleSubmit = async (formData) => {
        if (!company) return;
        setSaving(true);
        try {
            // Raw POST here would resolve @companies+POST → companies.create
            // (platform-reserved) and 403 every member — spoof PUT so the
            // dispatch lands on companies.edit. Same fix as CompanyFormPage.
            formData.append('_method', 'PUT');
            await axios.post(`api/companies/${company.id}`, formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            toast.success(t('Company profile saved successfully'));
            await fetchCompany();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save company profile'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={t('Settings')}
            description={t('Manage your company profile and preferences.')}
            loading={loading}
        >
            <CompanyForm
                company={company}
                onSubmit={handleSubmit}
                onCancel={() => window.location.reload()}
                loading={saving}
                user={user}
                readOnly={readOnly}
            />
        </FormContainer>
    );
}
