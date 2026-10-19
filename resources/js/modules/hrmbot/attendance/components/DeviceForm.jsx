import React, { useState } from 'react';
import { FormContainer, FormLabel, Button, AsyncSelect } from '../../../../components/shared';

export default function DeviceForm({ device = null, onSubmit, onCancel, loading = false }) {
    const [form, setForm] = useState({
        name: device?.name || '',
        device_type: device?.device_type || 'BIOMETRIC',
        serial_number: device?.serial_number || '',
        location_id: device?.location_id || '',
        is_active: device?.is_active ?? true,
    });

    const handleChange = (field, value) => {
        setForm((prev) => ({ ...prev, [field]: value || null }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit({
            ...form,
            location_id: form.location_id || null,
        });
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormContainer>
                <div>
                    <FormLabel required>Device Name</FormLabel>
                    <input
                        type="text"
                        value={form.name}
                        onChange={(e) => handleChange('name', e.target.value)}
                        required
                        className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        placeholder="e.g. Front Desk Biometric"
                    />
                </div>

                <div>
                    <FormLabel required>Device Type</FormLabel>
                    <select
                        value={form.device_type}
                        onChange={(e) => handleChange('device_type', e.target.value)}
                        className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                    >
                        <option value="BIOMETRIC">Biometric</option>
                        <option value="RFID">RFID</option>
                        <option value="NFC">NFC</option>
                        <option value="KIOSK">Kiosk</option>
                        <option value="PIN_PAD">PIN Pad</option>
                    </select>
                </div>

                <div>
                    <FormLabel>Serial Number</FormLabel>
                    <input
                        type="text"
                        value={form.serial_number}
                        onChange={(e) => handleChange('serial_number', e.target.value)}
                        className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        placeholder="Device serial number..."
                    />
                </div>

                <div>
                    <FormLabel>Location</FormLabel>
                    <AsyncSelect
                        value={form.location_id}
                        onChange={(val) => handleChange('location_id', val)}
                        endpoint="api/attendance/locations/search"
                        resolveEndpoint={(id) => `api/attendance/locations/${id}`}
                        valueKey="id"
                        itemLabel={(loc) => loc.name || `#${loc.id}`}
                        itemSublabel={(loc) => loc.address || null}
                        placeholder="No location assigned"
                    />
                </div>

                <label className="flex items-center gap-2 text-sm text-gray-600 dark:text-slate-400">
                    <input
                        type="checkbox"
                        checked={form.is_active}
                        onChange={(e) => handleChange('is_active', e.target.checked)}
                        className="w-4 h-4 rounded text-teal-600 focus:ring-teal-500"
                    />
                    Active
                </label>
            </FormContainer>

            <div className="flex justify-end gap-3 pt-2">
                <Button variant="danger_outline" onClick={onCancel} type="button">Cancel</Button>
                <Button variant="primary" type="submit" disabled={loading}>{loading ? 'Saving...' : device ? 'Update Device' : 'Create Device'}</Button>
            </div>
        </form>
    );
}
