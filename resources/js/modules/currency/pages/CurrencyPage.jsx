import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast, Modal } from '../../../components/shared';
import CurrencyTable from '../components/CurrencyTable';
import CurrencyForm from '../components/CurrencyForm';

export default function CurrencyPage({ permissions = [] }) {
    const [currencies, setCurrencies] = useState([]);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [showForm, setShowForm] = useState(false);
    const [editing, setEditing] = useState(null);
    const toast = useToast();

    const fetchCurrencies = async () => {
        setLoading(true);
        try {
            const res = await axios.get('api/currencies');
            setCurrencies(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to load currencies');
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchCurrencies();
    }, []);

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
                toast.success('Currency updated successfully');
            } else {
                await axios.post('api/currencies', form);
                toast.success('Currency created successfully');
            }
            setShowForm(false);
            setEditing(null);
            await fetchCurrencies();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save currency');
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async (currency) => {
        try {
            await axios.delete(`api/currencies/${currency.id}`);
            toast.success('Currency deleted successfully');
            await fetchCurrencies();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to delete currency');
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
            />

            <Modal
                isOpen={showForm}
                onClose={handleCancel}
                title={editing ? 'Edit Currency' : 'Add Currency'}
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
