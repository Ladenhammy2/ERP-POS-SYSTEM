import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { ArrowLeft, ArrowRight, Building2, Settings2, UserCircle2, Check } from 'lucide-react';
import { useToast, useT } from '@shared';

/**
 * Public self-registration — UltimatePOS-style 3-step wizard:
 *   1. Business Details  (name, logo, address, currency, timezone)
 *   2. Business Settings (tax labels/numbers, FY month, costing, profit %)
 *   3. Owner Info        (prefix, name, username, email, password, plan)
 *
 * Rendered unauthenticated inside the login screen — no CompanySettings
 * hooks. Package prices use neutral toLocaleString formatting.
 */

const PREFIXES = ['Mr', 'Mrs', 'Miss', 'Dr'];

const EMPTY = {
    // step 1
    company_name: '', start_date: '', currency_code: '', website: '',
    phone: '', alternate_phone: '', country: '', state: '', city: '',
    postal_code: '', landmark: '', timezone: '',
    // step 2
    tax_label_1: '', tax_number: '', tax_label_2: '', tax_number_2: '',
    fy_start_month: '', stock_accounting_method: 'wac', default_profit_percent: '',
    // step 3
    prefix: '', first_name: '', last_name: '', username: '',
    email: '', password: '', password_confirmation: '',
    package_id: '', referral_code: '',
};

const inputCls = 'w-full px-4 py-3.5 rounded-xl border border-gray-200 bg-gray-50 text-gray-900 text-[15px] focus:ring-2 focus:ring-yellow-400 focus:border-yellow-400 outline-none transition';
const labelCls = 'block text-[13px] font-medium text-gray-600 mb-1.5';

function Field({ label, required, children }) {
    return (
        <div>
            <label className={labelCls}>{label}{required && <span className="text-red-500"> *</span>}</label>
            {children}
        </div>
    );
}

export default function RegisterPage({ onSuccess, onBack }) {
    const toast = useToast();
    const t = useT();
    const INTERVAL_LABELS = { month: t('month'), year: t('year') };
    const STEPS = [
        { key: 'business', label: t('Business Details'), icon: Building2 },
        { key: 'settings', label: t('Business Settings'), icon: Settings2 },
        { key: 'owner', label: t('Owner Info'), icon: UserCircle2 },
    ];
    const MONTHS = [t('January'), t('February'), t('March'), t('April'), t('May'), t('June'),
        t('July'), t('August'), t('September'), t('October'), t('November'), t('December')];
    const COSTING = [
        { value: 'wac', label: t('Weighted Average (WAC)') },
        { value: 'fifo', label: t('FIFO') },
        { value: 'lifo', label: t('LIFO') },
    ];
    const PREFIX_LABELS = { Mr: t('Mr'), Mrs: t('Mrs'), Miss: t('Miss'), Dr: t('Dr') };
    const [step, setStep] = useState(0);
    const [form, setForm] = useState(() => ({
        ...EMPTY,
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
    }));
    const [options, setOptions] = useState({ currencies: [], packages: [], billing_currency: 'USD' });
    const [logoFile, setLogoFile] = useState(null);
    const [logoPreview, setLogoPreview] = useState(null);
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    const [registered, setRegistered] = useState(false);
    // Email proof-of-inbox: send a 6-digit code → verify → the token
    // below is what register() requires before provisioning a tenant.
    const [emailCode, setEmailCode] = useState('');
    const [codeSent, setCodeSent] = useState(false);
    const [codeBusy, setCodeBusy] = useState(false);
    const [verifyBusy, setVerifyBusy] = useState(false);
    const [emailVerified, setEmailVerified] = useState(false);
    const [verificationToken, setVerificationToken] = useState('');
    const [cooldown, setCooldown] = useState(0);

    const timezones = useMemo(() => {
        try { return Intl.supportedValuesOf('timeZone') || []; } catch { return ['UTC']; }
    }, []);

    useEffect(() => {
        axios.get('superadmin/api/register/options')
            .then((res) => setOptions(res.data))
            .catch(() => {});
    }, []);

    useEffect(() => {
        if (cooldown <= 0) return;
        const timer = setTimeout(() => setCooldown((c) => c - 1), 1000);
        return () => clearTimeout(timer);
    }, [cooldown]);

    const set = (key) => (e) => {
        setForm((f) => ({ ...f, [key]: e.target.value }));
        setErrors((err) => ({ ...err, [key]: undefined }));
    };

    // A different address needs its own proof — drop all prior state.
    const onEmailChange = (e) => {
        set('email')(e);
        setEmailVerified(false);
        setVerificationToken('');
        setCodeSent(false);
        setEmailCode('');
    };

    const emailLooksValid = /^\S+@\S+\.\S+$/.test(form.email.trim());

    const sendCode = async () => {
        if (!emailLooksValid) {
            setErrors((err) => ({ ...err, email: t('Enter a valid email first') }));
            return;
        }
        setCodeBusy(true);
        try {
            await axios.post('superadmin/api/register/send-code', { email: form.email.trim() });
            setCodeSent(true);
            setCooldown(30);
            toast.success(t('Verification code sent — check your inbox.'));
        } catch (e) {
            const data = e.response?.data;
            if (data?.errors?.email) setErrors((err) => ({ ...err, email: data.errors.email[0] }));
            else toast.error(data?.message || t('Could not send the code.'));
        } finally {
            setCodeBusy(false);
        }
    };

    const verifyCode = async () => {
        setVerifyBusy(true);
        try {
            const res = await axios.post('superadmin/api/register/verify-code', {
                email: form.email.trim(),
                code: emailCode.trim(),
            });
            setVerificationToken(res.data.verification_token);
            setEmailVerified(true);
            setErrors((err) => ({ ...err, email: undefined, code: undefined }));
            toast.success(t('Email verified.'));
        } catch (e) {
            const data = e.response?.data;
            toast.error(data?.message || t('Invalid code — try again.'));
        } finally {
            setVerifyBusy(false);
        }
    };

    const pickLogo = (e) => {
        const file = e.target.files?.[0];
        setLogoFile(file || null);
        setLogoPreview(file ? URL.createObjectURL(file) : null);
    };

    /** Client-side gate for each step — server still validates everything. */
    const stepErrors = (s) => {
        const err = {};
        if (s === 0) {
            if (!form.company_name.trim()) err.company_name = t('Business name is required');
            if (!form.currency_code) err.currency_code = t('Choose a currency');
            if (!form.country.trim()) err.country = t('Country is required');
            if (!form.state.trim()) err.state = t('State is required');
            if (!form.city.trim()) err.city = t('City is required');
            if (!form.postal_code.trim()) err.postal_code = t('Zip / postal code is required');
            if (!form.landmark.trim()) err.landmark = t('Landmark / address is required');
            if (!form.timezone) err.timezone = t('Choose a timezone');
        }
        if (s === 1) {
            if (!form.fy_start_month) err.fy_start_month = t('Choose a month');
            if (form.default_profit_percent !== '' && (isNaN(form.default_profit_percent) || Number(form.default_profit_percent) < 0 || Number(form.default_profit_percent) > 100)) {
                err.default_profit_percent = t('Enter a value between 0 and 100');
            }
        }
        if (s === 2) {
            if (!form.first_name.trim()) err.first_name = t('First name is required');
            if (form.username && form.username.length < 4) err.username = t('Username must be at least 4 characters');
            if (!/^\S+@\S+\.\S+$/.test(form.email)) err.email = t('Enter a valid email');
            else if (!verificationToken) err.email = t('Verify your email — send the code and enter it below.');
            if (form.password.length < 8 || !/[a-z]/.test(form.password) || !/[A-Z]/.test(form.password) || !/[0-9]/.test(form.password)) {
                err.password = t('Password needs 8+ characters with uppercase, lowercase and a number');
            }
            if (form.password !== form.password_confirmation) err.password_confirmation = t('Passwords do not match');
            if (!form.package_id) err.package_id = t('Choose a plan — every business needs one');
        }
        return err;
    };

    const next = () => {
        const err = stepErrors(step);
        setErrors(err);
        if (Object.keys(err).length === 0) setStep((s) => s + 1);
    };

    const fieldError = (key) => errors[key] && <p className="mt-1 text-xs text-red-500">{Array.isArray(errors[key]) ? errors[key][0] : errors[key]}</p>;

    const submit = async () => {
        const err = stepErrors(2);
        setErrors(err);
        if (Object.keys(err).length > 0) return;

        setBusy(true);
        try {
            const fd = new FormData();
            Object.entries(form).forEach(([k, v]) => {
                if (v === '' || v === null) return;
                fd.append(k, v);
            });
            fd.append('verification_token', verificationToken);
            if (logoFile) fd.append('logo', logoFile);

            await axios.post('superadmin/api/register', fd);
            setRegistered(true);
        } catch (e) {
            const data = e.response?.data;
            if (data?.errors) {
                // Map server errors back onto the step that owns the field
                setErrors(data.errors);
                const step1Keys = ['company_name','currency_code','country','state','city','postal_code','landmark','timezone','logo','website','phone'];
                const step2Keys = ['tax_label_1','tax_number','tax_label_2','tax_number_2','fy_start_month','stock_accounting_method','default_profit_percent'];
                const keys = Object.keys(data.errors);
                if (keys.some((k) => step1Keys.includes(k))) setStep(0);
                else if (keys.some((k) => step2Keys.includes(k))) setStep(1);
                toast.error(Object.values(data.errors).flat()[0]);
            } else {
                toast.error(data?.message || t('Registration failed.'));
            }
        } finally {
            setBusy(false);
        }
    };

    // Package prices are billed in the platform currency, not the
    // company currency chosen in step 1.
    const price = (p) => `${options.billing_currency} ${Number(p.price).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 4 })}`;

    if (registered) {
        return (
            <div className="mx-auto my-auto w-full max-w-lg">
                <div className="rounded-2xl border border-gray-200 bg-white p-8 text-center shadow-sm">
                    <div className="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-green-100">
                        <Check className="h-7 w-7 text-green-600" />
                    </div>
                    <h1 className="mb-2 text-2xl font-bold text-gray-800">{t('Check your inbox')}</h1>
                    <p className="mb-2 text-[15px] text-gray-600">
                        {t('{company} was registered. We sent an activation link to {email}.', { company: form.company_name, email: form.email })}
                    </p>
                    <p className="mb-6 text-[14px] text-gray-500">
                        {t("The link expires in 10 minutes — your account can't sign in until it's activated. If it lapses, request a new one from the sign-in page.")}
                    </p>
                    <button onClick={onBack} className="inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-5 py-2.5 text-[15px] font-medium text-gray-700 shadow-sm transition hover:border-gray-400 hover:bg-gray-50">
                        <ArrowLeft className="h-4 w-4" /> {t('Back to sign in')}
                    </button>
                </div>
            </div>
        );
    }

    return (
        <div className="mx-auto my-auto w-full">
            <button onClick={onBack} className="mb-5 inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-4 py-2 text-[15px] font-medium text-gray-700 shadow-sm transition hover:border-gray-400 hover:bg-gray-50">
                <ArrowLeft className="h-4 w-4" /> {t('Back to sign in')}
            </button>

            <div className="mb-6 flex items-center gap-3">
                <div className="flex h-12 w-12 items-center justify-center rounded-xl bg-yellow-100">
                    <Building2 className="h-6 w-6 text-yellow-600" />
                </div>
                <div>
                    <h1 className="text-3xl font-bold text-gray-800">{t('Register your business')}</h1>
                    <p className="text-[15px] text-gray-500">{t('Start your trial — no card required.')}</p>
                </div>
            </div>

            {/* Step indicator */}
            <ol className="mb-7 flex items-center">
                {STEPS.map((s, i) => {
                    const Icon = s.icon;
                    const done = i < step;
                    const active = i === step;
                    return (
                        <React.Fragment key={s.key}>
                            <li className="flex items-center gap-2">
                                <span className={`flex h-9 w-9 items-center justify-center rounded-full border-2 text-sm font-semibold transition ${
                                    done ? 'border-yellow-400 bg-yellow-400 text-gray-900'
                                        : active ? 'border-yellow-400 bg-yellow-50 text-yellow-700'
                                        : 'border-gray-200 bg-white text-gray-400'
                                }`}>
                                    {done ? <Check className="h-4 w-4" /> : <Icon className="h-4 w-4" />}
                                </span>
                                <span className={`text-sm font-medium hidden sm:block ${active ? 'text-gray-900' : 'text-gray-400'}`}>
                                    {s.label}
                                </span>
                            </li>
                            {i < STEPS.length - 1 && (
                                <li className={`mx-2 h-0.5 flex-1 rounded ${i < step ? 'bg-yellow-400' : 'bg-gray-200'}`} />
                            )}
                        </React.Fragment>
                    );
                })}
            </ol>

            <div className="rounded-2xl border border-gray-100 bg-white p-6 sm:p-8 shadow-sm">
                {/* ---------- Step 1: Business Details ---------- */}
                {step === 0 && (
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
                        <Field label={t('Business Name')} required>
                            <input className={inputCls} value={form.company_name} onChange={set('company_name')} />
                            {fieldError('company_name')}
                        </Field>
                        <Field label={t('Start Date')}>
                            <input type="date" className={inputCls} value={form.start_date} onChange={set('start_date')} />
                        </Field>
                        <Field label={t('Currency')} required>
                            <select className={inputCls} value={form.currency_code} onChange={set('currency_code')}>
                                <option value="">{t('Select currency')}</option>
                                {options.currencies.map((c) => (
                                    <option key={c.code} value={c.code}>{c.code} — {c.name} ({c.symbol})</option>
                                ))}
                            </select>
                            {fieldError('currency_code')}
                        </Field>
                        <Field label={t('Upload Logo')}>
                            <div className="flex items-center gap-3">
                                <input type="file" accept="image/jpeg,image/png,image/webp" onChange={pickLogo}
                                    className="text-sm text-gray-500 file:mr-3 file:rounded-lg file:border-0 file:bg-yellow-50 file:px-3 file:py-2 file:text-xs file:font-medium file:text-yellow-700" />
                                {logoPreview && <img src={logoPreview} alt="logo" className="h-10 w-10 rounded-lg object-cover border border-gray-200" />}
                            </div>
                            {fieldError('logo')}
                        </Field>
                        <Field label={t('Website')}>
                            <input className={inputCls} placeholder="https://…" value={form.website} onChange={set('website')} />
                            {fieldError('website')}
                        </Field>
                        <Field label={t('Business Contact Number')}>
                            <input className={inputCls} value={form.phone} onChange={set('phone')} />
                        </Field>
                        <Field label={t('Alternate Contact Number')}>
                            <input className={inputCls} value={form.alternate_phone} onChange={set('alternate_phone')} />
                        </Field>
                        <Field label={t('Country')} required>
                            <input className={inputCls} value={form.country} onChange={set('country')} />
                            {fieldError('country')}
                        </Field>
                        <Field label={t('State')} required>
                            <input className={inputCls} value={form.state} onChange={set('state')} />
                            {fieldError('state')}
                        </Field>
                        <Field label={t('City')} required>
                            <input className={inputCls} value={form.city} onChange={set('city')} />
                            {fieldError('city')}
                        </Field>
                        <Field label={t('Zip / Postal Code')} required>
                            <input className={inputCls} value={form.postal_code} onChange={set('postal_code')} />
                            {fieldError('postal_code')}
                        </Field>
                        <Field label={t('Landmark / Address')} required>
                            <input className={inputCls} value={form.landmark} onChange={set('landmark')} />
                            {fieldError('landmark')}
                        </Field>
                        <div className="sm:col-span-2">
                            <Field label={t('Time Zone')} required>
                                <select className={inputCls} value={form.timezone} onChange={set('timezone')}>
                                    <option value="">{t('Select timezone')}</option>
                                    {timezones.map((tz) => <option key={tz} value={tz}>{tz}</option>)}
                                </select>
                                {fieldError('timezone')}
                            </Field>
                        </div>
                    </div>
                )}

                {/* ---------- Step 2: Business Settings ---------- */}
                {step === 1 && (
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
                        <Field label={t('Tax 1 Name')}>
                            <input className={inputCls} placeholder={t('e.g. GST, VAT')} value={form.tax_label_1} onChange={set('tax_label_1')} />
                        </Field>
                        <Field label={t('Tax 1 Number')}>
                            <input className={inputCls} value={form.tax_number} onChange={set('tax_number')} />
                            {fieldError('tax_number')}
                        </Field>
                        <Field label={t('Tax 2 Name')}>
                            <input className={inputCls} placeholder={t('Optional')} value={form.tax_label_2} onChange={set('tax_label_2')} />
                        </Field>
                        <Field label={t('Tax 2 Number')}>
                            <input className={inputCls} value={form.tax_number_2} onChange={set('tax_number_2')} />
                        </Field>
                        <Field label={t('Financial Year Start Month')} required>
                            <select className={inputCls} value={form.fy_start_month} onChange={set('fy_start_month')}>
                                <option value="">{t('Select month')}</option>
                                {MONTHS.map((m, i) => <option key={m} value={i + 1}>{m}</option>)}
                            </select>
                            {fieldError('fy_start_month')}
                        </Field>
                        <Field label={t('Stock Accounting Method')}>
                            <select className={inputCls} value={form.stock_accounting_method} onChange={set('stock_accounting_method')}>
                                {COSTING.map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
                            </select>
                            <p className="mt-1 text-xs text-gray-400">{t('WAC is applied by the stock engine today.')}</p>
                        </Field>
                        <div className="sm:col-span-2">
                            <Field label={t('Default Profit Percent')}>
                                <input type="number" min="0" max="100" step="0.01" className={inputCls}
                                    placeholder={t('e.g. 25')} value={form.default_profit_percent} onChange={set('default_profit_percent')} />
                                {fieldError('default_profit_percent')}
                            </Field>
                        </div>
                    </div>
                )}

                {/* ---------- Step 3: Owner Info ---------- */}
                {step === 2 && (
                    <div className="space-y-5">
                        <div className="grid grid-cols-1 sm:grid-cols-4 gap-5">
                            <Field label={t('Prefix')}>
                                <select className={inputCls} value={form.prefix} onChange={set('prefix')}>
                                    <option value="">—</option>
                                    {PREFIXES.map((p) => <option key={p} value={p}>{PREFIX_LABELS[p] || p}</option>)}
                                </select>
                            </Field>
                            <div className="sm:col-span-2">
                                <Field label={t('First Name')} required>
                                    <input className={inputCls} value={form.first_name} onChange={set('first_name')} />
                                    {fieldError('first_name')}
                                </Field>
                            </div>
                            <Field label={t('Last Name')}>
                                <input className={inputCls} value={form.last_name} onChange={set('last_name')} />
                            </Field>
                        </div>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
                            <Field label={t('Username')}>
                                <input className={inputCls} value={form.username} onChange={set('username')} />
                                {fieldError('username')}
                            </Field>
                            <Field label={t('Email')} required>
                                <div className="flex gap-2">
                                    <input type="email" className={inputCls} value={form.email}
                                        onChange={onEmailChange} readOnly={emailVerified} />
                                    {emailVerified ? (
                                        <span className="inline-flex shrink-0 items-center gap-1.5 rounded-xl border border-green-200 bg-green-50 px-3 text-sm font-semibold text-green-700">
                                            <Check className="h-4 w-4" /> {t('Verified')}
                                        </span>
                                    ) : null}
                                    {emailVerified ? (
                                        <button type="button" onClick={() => onEmailChange({ target: { value: '' } })}
                                            className="shrink-0 text-xs font-medium text-gray-400 underline hover:text-gray-600">
                                            {t('Change')}
                                        </button>
                                    ) : (
                                        <button type="button" onClick={sendCode}
                                            disabled={codeBusy || !emailLooksValid || cooldown > 0}
                                            className="shrink-0 rounded-xl border border-yellow-400 bg-yellow-50 px-3 text-sm font-semibold text-yellow-700 transition hover:bg-yellow-100 disabled:cursor-not-allowed disabled:opacity-50">
                                            {codeBusy ? t('Sending…') : cooldown > 0 ? t('Resend ({n}s)', { n: cooldown }) : codeSent ? t('Resend code') : t('Send code')}
                                        </button>
                                    )}
                                </div>
                                {fieldError('email')}
                                {codeSent && !emailVerified && (
                                    <>
                                        <div className="mt-2 flex gap-2">
                                            <input inputMode="numeric" maxLength={6} placeholder={t('6-digit code')}
                                                className={`${inputCls} font-mono tracking-[0.3em]`}
                                                value={emailCode}
                                                onChange={(e) => setEmailCode(e.target.value.replace(/\D/g, ''))} />
                                            <button type="button" onClick={verifyCode}
                                                disabled={verifyBusy || emailCode.length !== 6}
                                                className="shrink-0 rounded-xl bg-yellow-400 px-4 text-sm font-semibold text-gray-900 transition hover:bg-yellow-500 disabled:opacity-50">
                                                {verifyBusy ? t('Verifying…') : t('Verify')}
                                            </button>
                                        </div>
                                        <p className="mt-1 text-xs text-gray-500">
                                            {t("We sent a 6-digit code to {email} — it expires in 10 minutes. Check spam if it doesn't arrive.", { email: form.email })}
                                        </p>
                                    </>
                                )}
                            </Field>
                            <Field label={t('Password')} required>
                                <input type="password" className={inputCls} value={form.password} onChange={set('password')} />
                                {fieldError('password')}
                            </Field>
                            <Field label={t('Confirm Password')} required>
                                <input type="password" className={inputCls} value={form.password_confirmation} onChange={set('password_confirmation')} />
                                {fieldError('password_confirmation')}
                            </Field>
                        </div>
                        <Field label={t('Referral Code (optional)')}>
                            <input className={`${inputCls} font-mono uppercase`} value={form.referral_code} onChange={set('referral_code')} />
                        </Field>

                        {options.packages.length > 0 && (
                            <div>
                                <p className="mb-2.5 text-[13px] font-medium text-gray-600">{t('Choose a plan')} <span className="text-red-500">*</span></p>
                                <div className="grid gap-3 sm:grid-cols-3">
                                    {options.packages.map((p) => (
                                        <button type="button" key={p.id}
                                            onClick={() => {
                                                setForm((f) => ({ ...f, package_id: p.id }));
                                                setErrors((err) => ({ ...err, package_id: undefined }));
                                            }}
                                            className={`rounded-xl border-2 p-4 text-left transition ${
                                                Number(form.package_id) === p.id
                                                    ? 'border-yellow-400 bg-yellow-50'
                                                    : 'border-gray-200 bg-white hover:border-gray-300'
                                            }`}>
                                            <p className="text-[15px] font-semibold text-gray-800">{p.name}</p>
                                            <p className="text-sm text-gray-500">{price(p)} / {INTERVAL_LABELS[p.interval] || p.interval}</p>
                                            {p.trial_days > 0 && <p className="mt-1 text-sm font-medium text-green-600">{t('{n}-day free trial', { n: p.trial_days })}</p>}
                                        </button>
                                    ))}
                                </div>
                                {fieldError('package_id')}
                            </div>
                        )}
                    </div>
                )}

                {/* Navigation */}
                <div className="mt-7 flex items-center justify-between">
                    <div>
                        {step > 0 && (
                            <button type="button" onClick={() => setStep((s) => s - 1)}
                                className="inline-flex items-center gap-1.5 text-[15px] font-medium text-gray-500 hover:text-gray-800">
                                <ArrowLeft className="h-4 w-4" /> {t('Back')}
                            </button>
                        )}
                    </div>
                    {step < STEPS.length - 1 ? (
                        <button type="button" onClick={next}
                            className="inline-flex items-center gap-1.5 rounded-xl bg-yellow-400 px-7 py-3.5 text-[15px] font-semibold text-gray-900 transition hover:bg-yellow-500">
                            {t('Next')} <ArrowRight className="h-4 w-4" />
                        </button>
                    ) : (
                        <button type="button" onClick={submit} disabled={busy}
                            className="rounded-xl bg-yellow-400 px-7 py-3.5 text-[15px] font-semibold text-gray-900 transition hover:bg-yellow-500 disabled:opacity-50">
                            {busy ? t('Registering…') : t('Create my business')}
                        </button>
                    )}
                </div>
            </div>
        </div>
    );
}
