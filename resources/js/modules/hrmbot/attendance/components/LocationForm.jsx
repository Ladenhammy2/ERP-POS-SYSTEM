import React, { useState } from 'react';
import { FormContainer, FormLabel, Button, useT } from '../../../../components/shared';

export default function LocationForm({ location = null, onSubmit, onCancel, loading = false }) {
    const t = useT();
    const [form, setForm] = useState({
        name: location?.name || '',
        address: location?.address || '',
        latitude: location?.latitude || '',
        longitude: location?.longitude || '',
        geofence_radius_meters: location?.geofence_radius_meters ?? 100,
        is_active: location?.is_active ?? true,
    });

    const handleChange = (field, value) => {
        setForm((prev) => ({ ...prev, [field]: value }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit({
            ...form,
            latitude: parseFloat(form.latitude),
            longitude: parseFloat(form.longitude),
            geofence_radius_meters: parseInt(form.geofence_radius_meters) || 100,
        });
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormContainer>
                <div>
                    <FormLabel required>{t('Location Name')}</FormLabel>
                    <input
                        type="text"
                        value={form.name}
                        onChange={(e) => handleChange('name', e.target.value)}
                        required
                        className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        placeholder={t('e.g. Head Office')}
                    />
                </div>

                <div>
                    <FormLabel>{t('Address')}</FormLabel>
                    <textarea
                        value={form.address}
                        onChange={(e) => handleChange('address', e.target.value)}
                        rows={2}
                        className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        placeholder={t('Street address...')}
                    />
                </div>

                <div className="grid grid-cols-2 gap-4">
                    <div>
                        <FormLabel required>{t('Latitude')}</FormLabel>
                        <input
                            type="number"
                            step="any"
                            value={form.latitude}
                            onChange={(e) => handleChange('latitude', e.target.value)}
                            required
                            className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                            placeholder={t('e.g. 30.0444')}
                        />
                    </div>
                    <div>
                        <FormLabel required>{t('Longitude')}</FormLabel>
                        <input
                            type="number"
                            step="any"
                            value={form.longitude}
                            onChange={(e) => handleChange('longitude', e.target.value)}
                            required
                            className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                            placeholder={t('e.g. 31.2357')}
                        />
                    </div>
                </div>

                <div>
                    <FormLabel>{t('Geofence Radius (meters)')}</FormLabel>
                    <input
                        type="number"
                        value={form.geofence_radius_meters}
                        onChange={(e) => handleChange('geofence_radius_meters', e.target.value)}
                        min="10"
                        max="10000"
                        className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                    />
                </div>

                <label className="flex items-center gap-2 text-sm text-gray-600 dark:text-slate-400">
                    <input
                        type="checkbox"
                        checked={form.is_active}
                        onChange={(e) => handleChange('is_active', e.target.checked)}
                        className="w-4 h-4 rounded text-teal-600 focus:ring-teal-500"
                    />
                    {t('Active')}
                </label>
            </FormContainer>

            <div className="flex justify-end gap-3 pt-2">
                <Button variant="danger_outline" onClick={onCancel} type="button">{t('Cancel')}</Button>
                <Button variant="primary" type="submit" disabled={loading}>{loading ? t('Saving...') : location ? t('Update Location') : t('Create Location')}</Button>
            </div>
        </form>
    );
}
