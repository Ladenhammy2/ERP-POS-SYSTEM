import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { FormContainer, useT } from '../../../../components/shared';
import DeliveryForm from '../components/DeliveryForm';

export default function DeliveryFormPage({ deliveryId, onCancel, currentUser }) {
    const [delivery, setDelivery] = useState(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const toast = useToast();
    const t = useT();

    const fetchDelivery = async () => {
        if (!deliveryId) return;
        try {
            const res = await axios.get(`api/deliveries/${deliveryId}`);
            setDelivery(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to load delivery'));
        }
    };

    const loadData = async () => {
        setLoading(true);
        await fetchDelivery();
        setLoading(false);
    };

    useEffect(() => {
        loadData();
    }, [deliveryId]);

    const handleSubmit = async (formData) => {
        setSaving(true);
        try {
            if (deliveryId) {
                await axios.put(`api/deliveries/${deliveryId}`, formData);
                toast.success(t('Delivery updated successfully'));
            } else {
                await axios.post('api/deliveries', formData);
                toast.success(t('Delivery created successfully'));
            }
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={deliveryId ? t('Edit Delivery') : t('New Delivery')}
            description={deliveryId ? t('Update the delivery details.') : t('Create a new delivery request for an employee.')}
            onBack={onCancel}
            backLabel={t('Back to Deliveries')}
            loading={deliveryId ? (loading || !delivery) : loading}
        >
            <DeliveryForm
                delivery={delivery}
                onSubmit={handleSubmit}
                onCancel={onCancel}
                loading={saving}
                currentUser={currentUser}
            />
        </FormContainer>
    );
}
