import React, { useEffect, useState, useRef } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import Button from '../../components/shared/Button';
import { FormContainer, FormSection, FormLabel, DateChooser } from '../../components/shared';
import { Save, Upload, FileText, X } from 'lucide-react';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function MyDocumentUploadPage({ onBack, preselectedTypeId }) {
    const [documentTypes, setDocumentTypes] = useState([]);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [selectedFile, setSelectedFile] = useState(null);
    const [dragOver, setDragOver] = useState(false);
    const fileInputRef = useRef(null);
    const toast = useToast();

    const [form, setForm] = useState({
        document_type_id: preselectedTypeId || '',
        document_number: '',
        issue_date: '',
        expiry_date: '',
        notes: '',
    });

    useEffect(() => {
        fetchDocumentTypes();
    }, []);

    const fetchDocumentTypes = async () => {
        try {
            const res = await axios.get('api/self/documents/required');
            // Get all active types from the required endpoint (includes non-required too)
            const types = res.data.data.map((item) => item.type).filter((t) => t.is_active);
            setDocumentTypes(types);
            if (preselectedTypeId) {
                setForm((p) => ({ ...p, document_type_id: preselectedTypeId }));
            }
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to load document types');
        } finally {
            setLoading(false);
        }
    };

    const selectedType = documentTypes.find((t) => t.id === form.document_type_id);

    const handleChange = (field, value) => setForm((p) => ({ ...p, [field]: value }));

    const handleFileSelect = (e) => {
        const file = e.target.files?.[0];
        if (file) handleFile(file);
    };

    const handleFile = (file) => {
        if (selectedType) {
            const ext = file.name.split('.').pop()?.toLowerCase();
            const allowed = selectedType.allowed_extensions || ['pdf', 'jpg', 'jpeg', 'png', 'docx'];
            if (!allowed.includes(ext)) {
                toast.error(`File type .${ext} not allowed. Accepted: ${allowed.join(', ')}`);
                return;
            }
            const sizeKb = Math.ceil(file.size / 1024);
            if (sizeKb > selectedType.max_file_size_kb) {
                toast.error(`File too large. Maximum: ${(selectedType.max_file_size_kb / 1024).toFixed(0)} MB`);
                return;
            }
        }
        setSelectedFile(file);
    };

    const handleDrop = (e) => {
        e.preventDefault();
        setDragOver(false);
        const file = e.dataTransfer.files?.[0];
        if (file) handleFile(file);
    };

    const clearFile = () => {
        setSelectedFile(null);
        if (fileInputRef.current) fileInputRef.current.value = '';
    };

    const handleSubmit = async (e) => {
        e?.preventDefault();
        if (!form.document_type_id) { toast.error('Please select a document type'); return; }
        if (!selectedFile) { toast.error('Please select a file to upload'); return; }
        if (selectedType?.requires_expiry && !form.expiry_date) { toast.error('Expiration date is required for this document type'); return; }

        setSaving(true);
        try {
            const formData = new FormData();
            formData.append('document_type_id', form.document_type_id);
            formData.append('file', selectedFile);
            if (form.document_number) formData.append('document_number', form.document_number);
            if (form.issue_date) formData.append('issue_date', form.issue_date);
            if (form.expiry_date) formData.append('expiry_date', form.expiry_date);
            if (form.notes) formData.append('notes', form.notes);

            await axios.post('api/self/documents', formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            toast.success('Document uploaded successfully');
            onBack?.();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to upload document');
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title="Upload Document"
            description="Submit a document for HR review. Only approved documents become part of your official record."
            onBack={onBack}
            backLabel="Back to My Documents"
            loading={loading}
        >
            <form onSubmit={handleSubmit} className="space-y-4">
                <FormSection title="Document Type" columns={1}>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Document Type *</FormLabel>
                        <select
                            value={form.document_type_id}
                            onChange={(e) => handleChange('document_type_id', e.target.value)}
                            required
                            className={inputClass}
                            disabled={!!preselectedTypeId}
                        >
                            <option value="">Select document type</option>
                            {documentTypes.map((t) => (
                                <option key={t.id} value={t.id}>
                                    {t.name}{t.is_required ? ' (Required)' : ''}
                                </option>
                            ))}
                        </select>
                        {selectedType && (
                            <div className="mt-2 text-xs text-gray-400 dark:text-slate-500 space-y-0.5">
                                <div>Allowed: {(selectedType.allowed_extensions || []).join(', ')}</div>
                                <div>Max size: {(selectedType.max_file_size_kb / 1024).toFixed(0)} MB</div>
                                {selectedType.requires_expiry && <div className="text-amber-500">Expiration date required</div>}
                                {selectedType.requires_approval && <div>Requires HR approval</div>}
                            </div>
                        )}
                    </div>
                </FormSection>

                <FormSection title="Document Details" columns={2}>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Document Number</FormLabel>
                        <input type="text" value={form.document_number} onChange={(e) => handleChange('document_number', e.target.value)} className={inputClass} placeholder="e.g. P123456789" />
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Issue Date</FormLabel>
                        <DateChooser
                            name="issue_date"
                            value={form.issue_date}
                            onChange={(val) => handleChange('issue_date', val)}
                            buttonClassName={inputClass}
                        />
                    </div>
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">
                            Expiration Date{selectedType?.requires_expiry ? ' *' : ''}
                        </FormLabel>
                        <DateChooser
                            name="expiry_date"
                            value={form.expiry_date}
                            onChange={(val) => handleChange('expiry_date', val)}
                            buttonClassName={inputClass}
                            required={selectedType?.requires_expiry}
                            minDate={form.issue_date || ''}
                        />
                    </div>
                </FormSection>

                <FormSection title="File Upload" columns={1}>
                    <div className="sm:col-span-2">
                        {!selectedFile ? (
                            <div
                                onDragOver={(e) => { e.preventDefault(); setDragOver(true); }}
                                onDragLeave={() => setDragOver(false)}
                                onDrop={handleDrop}
                                onClick={() => fileInputRef.current?.click()}
                                className={`border-2 border-dashed rounded-lg p-8 text-center cursor-pointer transition ${
                                    dragOver
                                        ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/20'
                                        : 'border-gray-300 dark:border-slate-600 hover:border-indigo-400'
                                }`}
                            >
                                <Upload className="w-10 h-10 text-gray-300 dark:text-slate-600 mx-auto mb-2" />
                                <p className="text-sm text-gray-600 dark:text-slate-300">Click to browse or drag a file here</p>
                                {selectedType && (
                                    <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">
                                        {(selectedType.allowed_extensions || []).join(', ')} · max {(selectedType.max_file_size_kb / 1024).toFixed(0)} MB
                                    </p>
                                )}
                            </div>
                        ) : (
                            <div className="flex items-center justify-between p-3 rounded-lg border border-gray-200 dark:border-slate-700 bg-gray-50 dark:bg-slate-800">
                                <div className="flex items-center gap-3 min-w-0">
                                    <FileText className="w-8 h-8 text-indigo-500 flex-shrink-0" />
                                    <div className="min-w-0">
                                        <div className="text-sm font-medium text-gray-900 dark:text-slate-100 truncate">{selectedFile.name}</div>
                                        <div className="text-xs text-gray-400 dark:text-slate-500">{(selectedFile.size / 1024).toFixed(0)} KB</div>
                                    </div>
                                </div>
                                <button type="button" onClick={clearFile} className="p-1.5 rounded hover:bg-gray-200 dark:hover:bg-slate-700">
                                    <X className="w-4 h-4 text-gray-500" />
                                </button>
                            </div>
                        )}
                        <input ref={fileInputRef} type="file" onChange={handleFileSelect} className="hidden" accept={selectedType?.allowed_extensions?.map((e) => '.' + e).join(',') || '.pdf,.jpg,.jpeg,.png'} />
                    </div>
                </FormSection>

                <FormSection title="Additional Notes" columns={1}>
                    <div className="sm:col-span-2">
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Notes</FormLabel>
                        <textarea value={form.notes} onChange={(e) => handleChange('notes', e.target.value)} rows={2} className={inputClass} placeholder="Any additional information about this document..." />
                    </div>
                </FormSection>

                <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-2">
                    <Button type="button" variant="danger_outline" onClick={onBack}>Cancel</Button>
                    <Button type="submit" variant="primary" icon={Upload} loading={saving}>
                        Create Document
                    </Button>
                </div>
            </form>
        </FormContainer>
    );
}
