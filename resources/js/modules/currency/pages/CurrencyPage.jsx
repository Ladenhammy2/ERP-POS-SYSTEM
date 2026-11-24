import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { useToast, Modal, useLiveRefresh, useT } from '../../../components/shared';
import CurrencyTable from '../components/CurrencyTable';
import CurrencyForm from '../components/CurrencyForm';

export default function CurrencyPage({ permissions = [], user = null }) {
    const [currencies, setCurrencies] = useState([]);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [showForm, setShowForm] = useState(false);
    const [editing, setEditing] = useState(null);
    const toast = useToast();
    const t = useT();

    const fetchCurrencies = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const res = await axios.get('api/currencies');
            setCurrencies(res.data.data);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || t('Failed to load currencies'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [toast]);

    useEffect(() => { fetchCurrencies(); }, [fetchCurrencies]);
    useLiveRefresh(() => fetchCurrencies({ silent: true }));

    const handleAdd = () => {
        setEditing(null);
        setShowForm(true);
    };

    const handleEdit = (currency) => {
        setEditing(currency);
        setShowForm(true);
    };

    const handleCancel = () => {
        setShowForm(false);
        setEditing(null);
    };

    const handleSubmit = async (form) => {
        setSaving(true);
        try {
            if (editing) {
                await axios.put(`api/currencies/${editing.id}`, form);
                toast.success(t('Currency updated successfully'));
            } else {
                await axios.post('api/currencies', form);
                toast.success(t('Currency created successfully'));
            }
            setShowForm(false);
            setEditing(null);
            await fetchCurrencies();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save currency'));
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async (currency) => {
        try {
            await axios.delete(`api/currencies/${currency.id}`);
            toast.success(t('Currency deleted successfully'));
            await fetchCurrencies();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete currency'));
        }
    };

    return (
        <div className="space-y-6">
            <CurrencyTable
                currencies={currencies}
                loading={loading}
                onAdd={handleAdd}
                onEdit={handleEdit}
                onDelete={handleDelete}
                permissions={permissions}
                user={user}
            />

            <Modal
                isOpen={showForm}
                onClose={handleCancel}
                title={editing ? t('Edit Currency') : t('Add Currency')}
                size="md"
            >
                <CurrencyForm
                    currency={editing}
                    onSubmit={handleSubmit}
                    onCancel={handleCancel}
                    loading={saving}
                />
            </Modal>
        </div>
    );
}
