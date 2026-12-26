import React, { useEffect, useState } from 'react';
import axios from 'axios';
import Button from '../../../../components/shared/Button';
import { FormSection, FormLabel, AsyncSelect, DateChooser, useT } from '../../../../components/shared';

const genders = ['male', 'female', 'other'];
const GENDER_LABELS = { male: 'Male', female: 'Female', other: 'Other' };
const employmentTypeLabels = { full_time: 'Full Time', part_time: 'Part Time', contract: 'Contract', intern: 'Intern' };
const employmentTypes = ['full_time', 'part_time', 'contract', 'intern'];
const statuses = ['active', 'inactive', 'terminated'];
const STATUS_LABELS = { active: 'Active', inactive: 'Inactive', terminated: 'Terminated' };

export default function EmployeeForm({ employee, departments, onSubmit, onCancel, loading }) {
    const t = useT();
    const [form, setForm] = useState({
        employee_number: '',
        first_name: '',
        middle_name: '',
        last_name: '',
        // profile_picture is upload-only — the file input carries it,
        // never a form field (a raw storage key fails the image rule).
        email: '',
        phone: '',
        gender: '',
        date_of_birth: '',
        national_id: '',
        address: '',
        emergency_contact_name: '',
        emergency_contact_phone: '',
        department_id: '',
        branch_id: '',
        job_title: '',
        date_of_hire: '',
        employment_type: 'full_time',
        status: 'active',
        termination_date: '',
        termination_reason: '',
        salary_1: '',
        currency_1: 'USD',
        salary_2: '',
        currency_2: '',
        bank_name: '',
        bank_account: '',
        tax_id: '',
        user_id: '',
    });

    useEffect(() => {
        if (employee) {
            setForm({
                employee_number: employee.employee_number || '',
                first_name: employee.first_name || '',
                middle_name: employee.middle_name || '',
                last_name: employee.last_name || '',
                // no profile_picture — see initial state note above
                email: employee.email || '',
                phone: employee.phone || '',
                gender: employee.gender || '',
                date_of_birth: employee.date_of_birth || '',
                national_id: employee.national_id || '',
                address: employee.address || '',
                emergency_contact_name: employee.emergency_contact_name || '',
                emergency_contact_phone: employee.emergency_contact_phone || '',
                department_id: employee.department_id || '',
                branch_id: employee.branch_id || '',
                job_title: employee.job_title || '',
                date_of_hire: employee.date_of_hire || '',
                employment_type: employee.employment_type || 'full_time',
                status: employee.status || 'active',
                termination_date: employee.termination_date || '',
                termination_reason: employee.termination_reason || '',
                salary_1: employee.salary_1 || '',
                currency_1: employee.currency_1 || 'USD',
                salary_2: employee.salary_2 || '',
                currency_2: employee.currency_2 || '',
                bank_name: employee.bank_name || '',
                bank_account: employee.bank_account || '',
                tax_id: employee.tax_id || '',
                user_id: employee.user_id || '',
            });
        }
    }, [employee]);

    const [branches, setBranches] = useState([]);

    useEffect(() => {
        axios.get('api/branches/search')
            .then((res) => {
                const list = res.data.data || [];
                setBranches(list);
                if (!employee && list.length) {
                    setForm((prev) => prev.branch_id ? prev : {
                        ...prev,
                        branch_id: res.data.current_id
                            ? String(res.data.current_id)
                            : (list.length === 1 ? String(list[0].id) : ''),
                    });
                }
            })
            .catch(() => {});
    }, [employee]);

    const [profilePictureFile, setProfilePictureFile] = useState(null);
    const [profilePicturePreview, setProfilePicturePreview] = useState(null);

    useEffect(() => {
        // photo_url is the scoped serve endpoint (profile_picture itself is
        // a storage key, not a fetchable URL).
        setProfilePicturePreview(employee?.photo_url || null);
    }, [employee]);

    const handleChange = (e) => {
        const { name, value } = e.target;
        setForm((prev) => ({ ...prev, [name]: value }));
    };

    const handleProfilePictureChange = (e) => {
        const file = e.target.files[0];
        if (file) {
            setProfilePictureFile(file);
            setProfilePicturePreview(URL.createObjectURL(file));
        }
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit?.(form, profilePictureFile);
    };

    const inputClass = "w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none";
    const labelClass = "block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1";

    return (
        <form onSubmit={handleSubmit} className="space-y-6">
            <FormSection title={t('Personal Details')}>
                <div className="sm:col-span-2 flex items-center gap-4">
                    <div className="flex-shrink-0">
                        {profilePicturePreview ? (
                            <img
                                src={profilePicturePreview}
                                alt={t('Profile')}
                                className="w-20 h-20 rounded-full object-cover border-2 border-slate-200 dark:border-slate-700"
                            />
                        ) : (
                            <div className="w-20 h-20 rounded-full bg-slate-200 dark:bg-slate-700 flex items-center justify-center text-slate-400 text-xs">
                                {t('No Photo')}
                            </div>
                        )}
                    </div>
                    <div className="flex-1">
                        <FormLabel className={labelClass}>{t('Profile Picture')}</FormLabel>
                        <input
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            onChange={handleProfilePictureChange}
                            className="w-full text-sm text-slate-700 dark:text-slate-300 file:mr-3 file:py-2 file:px-4 file:rounded-lg file:border-0 file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100 dark:file:bg-indigo-900 dark:file:text-indigo-300 cursor-pointer"
                        />
                        <p className="text-xs text-slate-400 mt-1">{t('Max 2MB. JPG, PNG, WEBP.')}</p>
                    </div>
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Employee Number')}</FormLabel>
                    <input name="employee_number" required value={form.employee_number} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Email')}</FormLabel>
                    <input name="email" type="email" required value={form.email} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('First Name')}</FormLabel>
                    <input name="first_name" required value={form.first_name} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Middle Name')}</FormLabel>
                    <input name="middle_name" value={form.middle_name} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Last Name')}</FormLabel>
                    <input name="last_name" required value={form.last_name} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Phone')}</FormLabel>
                    <input name="phone" value={form.phone} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Gender')}</FormLabel>
                    <select name="gender" value={form.gender} onChange={handleChange} className={inputClass}>
                        <option value="">{t('Select gender')}</option>
                        {genders.map((g) => (
                            <option key={g} value={g}>{t(GENDER_LABELS[g] || g)}</option>
                        ))}
                    </select>
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Date of Birth')}</FormLabel>
                    <DateChooser
                        name="date_of_birth"
                        value={form.date_of_birth}
                        onChange={(value) => handleChange({ target: { name: 'date_of_birth', value } })}
                        buttonClassName={inputClass}
                    />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('National ID')}</FormLabel>
                    <input name="national_id" value={form.national_id} onChange={handleChange} className={inputClass} />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>{t('Address')}</FormLabel>
                    <textarea name="address" rows={2} value={form.address} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Emergency Contact Name')}</FormLabel>
                    <input name="emergency_contact_name" value={form.emergency_contact_name} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Emergency Contact Phone')}</FormLabel>
                    <input name="emergency_contact_phone" value={form.emergency_contact_phone} onChange={handleChange} className={inputClass} />
                </div>
            </FormSection>

            <FormSection title={t('Job Details')}>
                <div>
                    <FormLabel className={labelClass}>{t('Department')}</FormLabel>
                    <AsyncSelect
                        value={form.department_id}
                        onChange={(val) => setForm((prev) => ({ ...prev, department_id: val }))}
                        endpoint="api/departments/search"
                        resolveEndpoint={(id) => `api/departments/${id}/lookup`}
                        valueKey="id"
                        itemLabel={(d) => d.name || `#${d.id}`}
                        itemSublabel={(d) => d.code || null}
                        placeholder={t('Select department')}
                    />
                </div>
                {branches.length > 0 && (
                    <div>
                        <FormLabel className={labelClass}>{t('Branch')}</FormLabel>
                        <AsyncSelect
                            value={form.branch_id}
                            onChange={(val) => setForm((prev) => ({ ...prev, branch_id: val }))}
                            endpoint="api/branches/search"
                            resolveEndpoint={(id) => `api/branches/${id}`}
                            valueKey="id"
                            itemLabel={(b) => b.name || `#${b.id}`}
                            itemSublabel={(b) => b.code || null}
                            placeholder={t('Select branch')}
                        />
                    </div>
                )}
                <div>
                    <FormLabel className={labelClass}>{t('Job Title')}</FormLabel>
                    <input name="job_title" required value={form.job_title} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Date of Hire')}</FormLabel>
                    <DateChooser
                        name="date_of_hire"
                        value={form.date_of_hire}
                        onChange={(value) => handleChange({ target: { name: 'date_of_hire', value } })}
                        buttonClassName={inputClass}
                    />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Employment Type')}</FormLabel>
                    <select name="employment_type" value={form.employment_type} onChange={handleChange} className={inputClass}>
                        {employmentTypes.map((tp) => (
                            <option key={tp} value={tp}>{t(employmentTypeLabels[tp] || tp)}</option>
                        ))}
                    </select>
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Status')}</FormLabel>
                    <select name="status" value={form.status} onChange={handleChange} className={inputClass}>
                        {statuses.map((s) => (
                            <option key={s} value={s}>{t(STATUS_LABELS[s] || s)}</option>
                        ))}
                    </select>
                </div>
                {form.status === 'terminated' && (
                    <>
                        <div>
                            <FormLabel className={labelClass}>{t('Termination Date')} *</FormLabel>
                            <DateChooser
                                name="termination_date"
                                required
                                value={form.termination_date}
                                onChange={(value) => handleChange({ target: { name: 'termination_date', value } })}
                                buttonClassName={inputClass}
                            />
                        </div>
                        <div>
                            <FormLabel className={labelClass}>{t('Reason for Termination')} *</FormLabel>
                            <textarea name="termination_reason" rows={2} required maxLength={500} value={form.termination_reason} onChange={handleChange} className={inputClass} />
                        </div>
                    </>
                )}
                <div>
                    <FormLabel className={labelClass}>{t('Linked User Account')}</FormLabel>
                    <AsyncSelect
                        value={form.user_id}
                        onChange={(val) => setForm((prev) => ({ ...prev, user_id: val }))}
                        endpoint="api/users/search"
                        resolveEndpoint={(id) => `api/users/${id}/lookup`}
                        valueKey="id"
                        itemLabel={(u) => u.name || `#${u.id}`}
                        itemSublabel={(u) => u.email || null}
                        searchParams={{ unlinked_only: 1, current_employee_id: employee?.id || 0 }}
                        placeholder={t('Link a login (optional)')}
                    />
                </div>
            </FormSection>

            <FormSection title={t('Salary Details')}>
                <div>
                    <FormLabel className={labelClass}>{t('Primary Salary')}</FormLabel>
                    <input name="salary_1" type="number" step="0.01" min="0" required value={form.salary_1} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>Primary Currency *</FormLabel>
                    <AsyncSelect
                        value={form.currency_1}
                        onChange={(val) => setForm((prev) => ({ ...prev, currency_1: val }))}
                        endpoint="api/currencies/search"
                        resolveEndpoint={(id) => `api/currencies/${id}/lookup`}
                        valueKey="code"
                        itemLabel={(c) => c.code || `#${c.id}`}
                        itemSublabel={(c) => c.name || null}
                        placeholder={t('Select currency')}
                        required
                    />
                </div>
                <div>
                    <FormLabel className={labelClass}>Secondary Salary{form.currency_2 ? ' *' : ''}</FormLabel>
                    <input name="salary_2" type="number" step="0.01" min="0" required={!!form.currency_2} value={form.salary_2} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>Secondary Currency{form.salary_2 !== '' && form.salary_2 !== null && form.salary_2 !== undefined ? ' *' : ''}</FormLabel>
                    <AsyncSelect
                        required={form.salary_2 !== '' && form.salary_2 !== null && form.salary_2 !== undefined}
                        value={form.currency_2}
                        onChange={(val) => setForm((prev) => ({ ...prev, currency_2: val }))}
                        endpoint="api/currencies/search"
                        resolveEndpoint={(id) => `api/currencies/${id}/lookup`}
                        valueKey="code"
                        itemLabel={(c) => c.code || `#${c.id}`}
                        itemSublabel={(c) => c.name || null}
                        placeholder={t('Select currency')}
                    />
                </div>
            </FormSection>

            <FormSection title={t('Bank & Tax Details')}>
                <div>
                    <FormLabel className={labelClass}>{t('Bank Name')}</FormLabel>
                    <input name="bank_name" value={form.bank_name} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Bank Account')}</FormLabel>
                    <input name="bank_account" value={form.bank_account} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Tax ID')}</FormLabel>
                    <input name="tax_id" value={form.tax_id} onChange={handleChange} className={inputClass} />
                </div>
            </FormSection>

            <div className="flex justify-end gap-3 pt-2">
                <Button type="button" variant="danger_outline" onClick={onCancel}>
                    {t('Cancel')}
                </Button>
                <Button type="submit" variant="primary" disabled={loading}>
                    {loading ? t('Saving...') : employee ? t('Update Employee') : t('Create Employee')}
                </Button>
            </div>
        </form>
    );
}
