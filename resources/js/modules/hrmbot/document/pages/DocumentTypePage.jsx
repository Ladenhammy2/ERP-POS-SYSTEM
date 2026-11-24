import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { Button, FormContainer, Modal, DeleteConfirmation, useServerTable, useT } from '../../../../components/shared';
import DocumentTypeTable from '../components/DocumentTypeTable';
import DocumentTypeForm from '../components/DocumentTypeForm';
import { Plus, FileText } from 'lucide-react';

export default function DocumentTypePage({ permissions = [], onBack }) {
    const canManageTypes = permissions.includes('document_type.manage');
    const [showForm, setShowForm] = useState(false);
    const table = useServerTable('api/document-types', { defaultSort: 'category', defaultDir: 'asc' });
    const [editingType, setEditingType] = useState(null);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState(null);
    const toast = useToast();
    const t = useT();

    const handleSubmit = async (formData) => {
        setSaving(true);
        try {
            if (editingType) {
                await axios.put(`api/document-types/${editingType.id}`, formData);
                toast.success(t('Document type updated'));
            } else {
                await axios.post('api/document-types', formData);
                toast.success(t('Document type created'));
            }
            setShowForm(false);
            setEditingType(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save'));
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async () => {
        if (!deleting) return;
        try {
            await axios.delete(`api/document-types/${deleting.id}`);
            toast.success(t('Document type deleted'));
            setDeleting(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete'));
        }
    };

    if (showForm) {
        return (
            <FormContainer
                title={editingType ? t('Edit Document Type') : t('New Document Type')}
                description={editingType ? t('Update the document type configuration.') : t('Create a new configurable document type.')}
                onBack={() => { setShowForm(false); setEditingType(null); }}
                backLabel={t('Back to Document Types')}
            >
                <DocumentTypeForm
                    type={editingType}
                    onSubmit={handleSubmit}
                    onCancel={() => { setShowForm(false); setEditingType(null); }}
                    loading={saving}
                />
            </FormContainer>
        );
    }

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <FileText className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-slate-800 dark:text-white">{t('Document Types')}</h2>
                        <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">{t('Configure document categories and requirements.')}</p>
                    </div>
                </div>
                <div className="flex items-center gap-2">
                    {canManageTypes && (
                        <Button variant="primary" icon={Plus} onClick={() => { setEditingType(null); setShowForm(true); }}>
                            {t('New Document Type')}
                        </Button>
                    )}
                    {onBack && <Button variant="secondary" onClick={onBack}>{t('Back to Documents')}</Button>}
                </div>
            </div>

            <DocumentTypeTable
                table={table}
                onEdit={canManageTypes ? (type) => { setEditingType(type); setShowForm(true); } : undefined}
                onDelete={canManageTypes ? (type) => setDeleting(type) : undefined}
            />

            <DeleteConfirmation
                isOpen={!!deleting}
                title={t('Delete Document Type')}
                message={t('Permanently delete "{name}"? Only types with no filed documents can be deleted — to retire a type that\'s in use, deactivate it instead (it leaves the lists but keeps all documents and history).', { name: deleting?.name })}
                onConfirm={handleDelete}
                onCancel={() => setDeleting(null)}
            />
        </div>
    );
}
