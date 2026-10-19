import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Button from '../../../../components/shared/Button';
import { DataTable, useServerTable } from '../../../../components/shared';
import { Award, Plus, Trash2, Pencil, X } from 'lucide-react';

export default function ActivityBadgesPage({ permissions = [] }) {
    const canManageBadges = permissions.includes('activities.badges.manage');
    const table = useServerTable('api/activity-badges', { defaultSort: 'name', defaultDir: 'asc' });
    const [showForm, setShowForm] = useState(false);
    const [editingBadge, setEditingBadge] = useState(null);
    const [form, setForm] = useState({ name: '', description: '', icon: 'Award', criteria_type: '', criteria_threshold: '' });
    const [saving, setSaving] = useState(false);
    const toast = useToast();

    const handleSubmit = async (e) => {
        e.preventDefault();
        setSaving(true);
        const data = {
            name: form.name,
            description: form.description,
            icon: form.icon,
            criteria: form.criteria_type ? { type: form.criteria_type, threshold: Number(form.criteria_threshold) || 0 } : null,
        };
        try {
            if (editingBadge) {
                await axios.put(`api/activity-badges/${editingBadge.id}`, data);
                toast.success('Badge updated');
            } else {
                await axios.post('api/activity-badges', data);
                toast.success('Badge created');
            }
            setShowForm(false);
            setEditingBadge(null);
            setForm({ name: '', description: '', icon: 'Award', criteria_type: '', criteria_threshold: '' });
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save badge');
        } finally {
            setSaving(false);
        }
    };

    const handleEdit = (badge) => {
        setEditingBadge(badge);
        setForm({
            name: badge.name,
            description: badge.description || '',
            icon: badge.icon || 'Award',
            criteria_type: badge.criteria?.type || '',
            criteria_threshold: badge.criteria?.threshold || '',
        });
        setShowForm(true);
    };

    const handleDelete = async (badge) => {
        if (!confirm(`Delete badge "${badge.name}"?`)) return;
        try {
            await axios.delete(`api/activity-badges/${badge.id}`);
            toast.success('Badge deleted');
            table.refresh();
        } catch (err) {
            toast.error('Delete failed');
        }
    };

    const inputClass = 'w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none';

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <Award className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-gray-800 dark:text-white">Activity Badges</h2>
                        <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">Create and manage engagement badges for activities.</p>
                    </div>
                </div>
                {canManageBadges && (
                    <Button onClick={() => { setShowForm(true); setEditingBadge(null); setForm({ name: '', description: '', icon: 'Award', criteria_type: '', criteria_threshold: '' }); }} icon={Plus} variant="primary">
                        Add Badge
                    </Button>
                )}
            </div>

            {showForm && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <div className="flex items-center justify-between mb-4">
                        <h3 className="text-lg font-semibold text-gray-800 dark:text-white">{editingBadge ? 'Edit Badge' : 'New Badge'}</h3>
                        <button onClick={() => { setShowForm(false); setEditingBadge(null); }} className="p-1.5 hover:bg-slate-100 dark:hover:bg-slate-800 rounded-lg">
                            <X className="w-5 h-5 text-slate-400" />
                        </button>
                    </div>
                    <form onSubmit={handleSubmit} className="space-y-4">
                        <div className="grid grid-cols-2 gap-4">
                            <div>
                                <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Badge Name *</label>
                                <input required value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} className={inputClass} />
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Icon Name</label>
                                <input value={form.icon} onChange={(e) => setForm({ ...form, icon: e.target.value })} className={inputClass} placeholder="e.g. Award, Star, Trophy" />
                            </div>
                            <div className="sm:col-span-2">
                                <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Description</label>
                                <textarea rows={2} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} className={inputClass} />
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Criteria Type</label>
                                <select value={form.criteria_type} onChange={(e) => setForm({ ...form, criteria_type: e.target.value })} className={inputClass}>
                                    <option value="">None</option>
                                    <option value="participation_count">Participation Count</option>
                                    <option value="feedback_count">Feedback Count</option>
                                    <option value="media_count">Media Count</option>
                                    <option value="organizer_count">Organizer Count</option>
                                    <option value="perfect_attendance">Perfect Attendance</option>
                                </select>
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Threshold</label>
                                <input type="number" min="1" value={form.criteria_threshold} onChange={(e) => setForm({ ...form, criteria_threshold: e.target.value })} className={inputClass} placeholder="e.g. 5" />
                            </div>
                        </div>
                        <div className="flex justify-end gap-3">
                            <Button type="button" variant="danger_outline" onClick={() => { setShowForm(false); setEditingBadge(null); }}>Cancel</Button>
                            <Button type="submit" variant="primary" disabled={saving}>{saving ? 'Saving...' : editingBadge ? 'Update Badge' : 'Create Badge'}</Button>
                        </div>
                    </form>
                </div>
            )}

            <DataTable
                title="Badges"
                columns={[
                    {
                        key: 'name',
                        label: 'Badge',
                        sortable: true,
                        render: (badge) => (
                            <div className="flex items-center gap-3">
                                <div className="w-9 h-9 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                                    <Award className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                                </div>
                                <div>
                                    <p className="font-medium text-gray-800 dark:text-white">{badge.name}</p>
                                    <p className="text-xs text-gray-400 dark:text-slate-500">{badge.description || 'No description'}</p>
                                </div>
                            </div>
                        ),
                    },
                    {
                        key: 'criteria',
                        label: 'Criteria',
                        sortable: false,
                        render: (badge) => badge.criteria
                            ? `${badge.criteria.type?.replace(/_/g, ' ')} ≥ ${badge.criteria.threshold}`
                            : '—',
                    },
                    {
                        key: 'user_badges_count',
                        label: 'Awarded',
                        sortable: true,
                        render: (badge) => badge.user_badges_count || 0,
                    },
                    ...(canManageBadges ? [{
                        key: 'actions',
                        label: 'Actions',
                        sortable: false,
                        render: (badge) => (
                            <DataTable.ActionMenu
                                actions={[
                                    { label: 'Edit', icon: Pencil, variant: 'indigo', onClick: () => handleEdit(badge) },
                                    { label: 'Delete', icon: Trash2, variant: 'danger', onClick: () => handleDelete(badge) },
                                ]}
                                row={badge}
                            />
                        ),
                    }] : []),
                ]}
                {...table.tableProps}
                searchable
                exportFilename="activity-badges"
                emptyMessage="No badges created yet"
            />
        </div>
    );
}
