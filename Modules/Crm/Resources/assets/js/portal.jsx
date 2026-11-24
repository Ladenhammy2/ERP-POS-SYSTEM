/**
 * CRM client portal — standalone React entry mounted on /crm/portal.
 * Deliberately dependency-light (no @shared): portal users are CRM
 * contacts, not system users, and shared components assume admin
 * contexts like company settings providers.
 */
import React, { useCallback, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import axios from 'axios';
import { installCsrfRecovery } from '@app/lib/csrfRecovery';
import { t, setDictionary } from '@app/lib/translate';

// Resolve API paths against the app's base path — the app may be served
// from a subdirectory (e.g. /pay) or a root vhost, so derive it from the
// page URL rather than hardcoding '/'.
const appBase = window.location.pathname.replace(/crm\/portal.*$/, '');
axios.defaults.baseURL = appBase;
axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
// CSRF rides the XSRF-TOKEN cookie, never a pinned header — a pinned
// meta-tag token goes stale and 419s; a 419 refreshes once and retries.
installCsrfRecovery(axios);

const money = (n) => new Intl.NumberFormat(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(n) || 0);
const fmtDate = (d) => (d ? new Date(d).toLocaleDateString() : '—');
const fmtDateTime = (d) => (d ? new Date(d).toLocaleString() : '—');

function Login({ onLogin }) {
    const [form, setForm] = useState({ username: '', password: '' });
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);

    const submit = async (e) => {
        e.preventDefault();
        setBusy(true);
        setError('');
        try {
            const res = await axios.post('crm/api/portal/login', form);
            onLogin(res.data.data.contact);
        } catch (err) {
            setError(err.response?.data?.message || t('Login failed.'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="min-h-screen flex items-center justify-center px-4">
            <form onSubmit={submit} className="w-full max-w-sm bg-white rounded-2xl shadow-lg p-8 space-y-4">
                <h1 className="text-xl font-semibold text-gray-900">{t('Client Portal')}</h1>
                <p className="text-sm text-gray-500">{t('Sign in to view your invoices, statements and scheduled follow-ups.')}</p>
                {error && <p className="text-sm text-red-600 bg-red-50 rounded-lg px-3 py-2">{error}</p>}
                <input
                    required type="text" placeholder={t('Username')} value={form.username}
                    onChange={(e) => setForm({ ...form, username: e.target.value })}
                    className="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
                />
                <input
                    required type="password" placeholder={t('Password')} value={form.password}
                    onChange={(e) => setForm({ ...form, password: e.target.value })}
                    className="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
                />
                <button type="submit" disabled={busy}
                    className="w-full bg-indigo-600 hover:bg-indigo-700 text-white font-medium rounded-lg py-2 text-sm disabled:opacity-60">
                    {busy ? t('Signing in…') : t('Sign In')}
                </button>
            </form>
        </div>
    );
}

function StatusBadge({ status }) {
    const cls = {
        PAID: 'bg-green-100 text-green-700',
        PARTIALLY_PAID: 'bg-amber-100 text-amber-700',
        UNPAID: 'bg-red-100 text-red-700',
    }[status] || 'bg-gray-100 text-gray-600';
    return <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${cls}`}>{t((status || '').replace(/_/g, ' '))}</span>;
}

function Invoices() {
    const [rows, setRows] = useState(null);
    const [detail, setDetail] = useState(null);

    useEffect(() => {
        axios.get('crm/api/portal/invoices', { params: { per_page: 50 } })
            .then((r) => setRows(r.data.data || []))
            .catch(() => setRows([]));
    }, []);

    const open = async (id) => {
        try {
            const res = await axios.get(`crm/api/portal/invoices/${id}`);
            setDetail(res.data.data);
        } catch (e) { /* ignore */ }
    };

    if (rows === null) return <p className="text-sm text-gray-400 py-8 text-center">{t('Loading…')}</p>;
    if (rows.length === 0) return <p className="text-sm text-gray-400 py-8 text-center">{t('No invoices yet.')}</p>;

    return (
        <>
            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="text-left text-xs uppercase text-gray-400 border-b">
                            <th className="py-2 pr-4">{t('Invoice')}</th>
                            <th className="py-2 pr-4">{t('Date')}</th>
                            <th className="py-2 pr-4">{t('Due')}</th>
                            <th className="py-2 pr-4 text-right">{t('Total')}</th>
                            <th className="py-2 pr-4 text-right">{t('Balance')}</th>
                            <th className="py-2">{t('Status')}</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {rows.map((s) => (
                            <tr key={s.id} onClick={() => open(s.id)} className="cursor-pointer hover:bg-gray-50">
                                <td className="py-2.5 pr-4 font-mono font-medium text-blue-600">{s.invoice_no}</td>
                                <td className="py-2.5 pr-4">{fmtDate(s.sale_date)}</td>
                                <td className="py-2.5 pr-4">{fmtDate(s.due_date)}</td>
                                <td className="py-2.5 pr-4 text-right font-medium">{money(s.grand_total)}</td>
                                <td className="py-2.5 pr-4 text-right">{money(s.balance_due)}</td>
                                <td className="py-2.5"><StatusBadge status={s.payment_status} /></td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {detail && (
                <div className="fixed inset-0 bg-black/40 flex items-center justify-center p-4 z-50" onClick={() => setDetail(null)}>
                    <div className="bg-white rounded-2xl shadow-xl max-w-2xl w-full p-6 max-h-[85vh] overflow-y-auto" onClick={(e) => e.stopPropagation()}>
                        <div className="flex items-center justify-between mb-4">
                            <h3 className="text-lg font-semibold font-mono">{detail.invoice_no}</h3>
                            <div className="flex gap-2">
                                <a href={`${appBase}crm/api/portal/invoices/${detail.id}/pdf`} target="_blank" rel="noreferrer"
                                    className="text-sm text-blue-600 hover:underline">{t('Download PDF')}</a>
                                <button onClick={() => setDetail(null)} className="text-gray-400 hover:text-gray-600 text-xl leading-none">&times;</button>
                            </div>
                        </div>
                        <table className="w-full text-sm mb-4">
                            <thead>
                                <tr className="text-left text-xs uppercase text-gray-400 border-b">
                                    <th className="py-2">{t('Item')}</th>
                                    <th className="py-2 text-right">{t('Qty')}</th>
                                    <th className="py-2 text-right">{t('Price')}</th>
                                    <th className="py-2 text-right">{t('Total')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {(detail.items || []).map((item) => (
                                    <tr key={item.id}>
                                        <td className="py-2">{item.product?.name || '—'} <span className="text-xs text-gray-400">{item.product?.sku}</span></td>
                                        <td className="py-2 text-right">{item.quantity}</td>
                                        <td className="py-2 text-right">{money(item.unit_price)}</td>
                                        <td className="py-2 text-right font-medium">{money(item.line_total ?? item.quantity * item.unit_price)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        <div className="text-right space-y-1 text-sm">
                            <p>{t('Grand Total')}: <span className="font-semibold">{money(detail.grand_total)}</span></p>
                            <p>{t('Balance Due')}: <span className="font-semibold text-red-600">{money(detail.balance_due)}</span></p>
                        </div>
                        {(detail.payments || []).length > 0 && (
                            <>
                                <h4 className="text-xs font-semibold uppercase text-gray-400 mt-4 mb-2">{t('Payments')}</h4>
                                <ul className="text-sm space-y-1">
                                    {detail.payments.map((p) => (
                                        <li key={p.id} className="flex justify-between">
                                            <span>{fmtDate(p.payment_date)} — {p.payment_method}</span>
                                            <span className="font-medium text-green-600">{money(p.amount)}</span>
                                        </li>
                                    ))}
                                </ul>
                            </>
                        )}
                    </div>
                </div>
            )}
        </>
    );
}

function Ledger() {
    const [data, setData] = useState(null);

    useEffect(() => {
        axios.get('crm/api/portal/ledger')
            .then((r) => setData(r.data.data))
            .catch(() => setData({ entries: [], balance: 0 }));
    }, []);

    if (!data) return <p className="text-sm text-gray-400 py-8 text-center">{t('Loading…')}</p>;

    return (
        <div>
            <div className="flex justify-between items-center mb-4 bg-gray-50 rounded-lg px-4 py-3">
                <span className="text-sm font-medium text-gray-600">{t('Outstanding Balance')}</span>
                <span className={`text-lg font-bold ${data.balance > 0 ? 'text-red-600' : 'text-green-600'}`}>{money(data.balance)}</span>
            </div>
            {data.entries.length === 0 ? (
                <p className="text-sm text-gray-400 py-8 text-center">{t('No transactions.')}</p>
            ) : (
                <table className="w-full text-sm">
                    <thead>
                        <tr className="text-left text-xs uppercase text-gray-400 border-b">
                            <th className="py-2 pr-4">{t('Date')}</th>
                            <th className="py-2 pr-4">{t('Description')}</th>
                            <th className="py-2 pr-4 text-right">{t('Debit')}</th>
                            <th className="py-2 pr-4 text-right">{t('Credit')}</th>
                            <th className="py-2 text-right">{t('Balance')}</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {data.entries.map((e, i) => (
                            <tr key={i}>
                                <td className="py-2.5 pr-4 whitespace-nowrap">{fmtDate(e.date)}</td>
                                <td className="py-2.5 pr-4">{e.description}</td>
                                <td className="py-2.5 pr-4 text-right">{e.debit ? money(e.debit) : '—'}</td>
                                <td className="py-2.5 pr-4 text-right text-green-600">{e.credit ? money(e.credit) : '—'}</td>
                                <td className="py-2.5 text-right font-medium">{money(e.balance)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
        </div>
    );
}

function Followups() {
    const [rows, setRows] = useState(null);

    useEffect(() => {
        axios.get('crm/api/portal/followups')
            .then((r) => setRows(r.data.data || []))
            .catch(() => setRows([]));
    }, []);

    if (rows === null) return <p className="text-sm text-gray-400 py-8 text-center">{t('Loading…')}</p>;
    if (rows.length === 0) return <p className="text-sm text-gray-400 py-8 text-center">{t('No upcoming follow-ups.')}</p>;

    return (
        <ul className="space-y-2">
            {rows.map((f) => (
                <li key={f.id} className="bg-white border rounded-lg p-3 flex items-center gap-3">
                    {f.category?.color_code && <span className="w-3 h-3 rounded-full shrink-0" style={{ backgroundColor: f.category.color_code }} />}
                    <div className="min-w-0 flex-1">
                        <p className="font-medium text-sm truncate">{f.title}</p>
                        {f.description && <p className="text-xs text-gray-500 truncate">{f.description}</p>}
                    </div>
                    <span className="text-xs text-gray-500 whitespace-nowrap">{fmtDateTime(f.start_datetime)}</span>
                </li>
            ))}
        </ul>
    );
}

function Profile({ contact }) {
    const [profile, setProfile] = useState(null);
    useEffect(() => {
        axios.get('crm/api/portal/profile').then((r) => setProfile(r.data.data)).catch(() => {});
    }, []);

    const p = profile || contact;
    const rows = [
        [t('Name'), `${p.prefix || ''} ${p.first_name || ''} ${p.last_name || ''}`.trim()],
        [t('Company'), p.company_name],
        [t('Email'), p.email],
        [t('Mobile'), p.mobile],
        [t('Tax Number'), p.tax_number],
        [t('Address'), [p.address_line_1, p.address_line_2, p.city, p.state, p.country, p.zip_code].filter(Boolean).join(', ')],
    ];

    return (
        <dl className="divide-y">
            {rows.map(([k, v]) => (
                <div key={k} className="py-2.5 grid grid-cols-3 gap-4 text-sm">
                    <dt className="text-gray-500">{k}</dt>
                    <dd className="col-span-2 font-medium">{v || '—'}</dd>
                </div>
            ))}
        </dl>
    );
}

function App() {
    const [contact, setContact] = useState(null);
    const [checked, setChecked] = useState(false);
    const [dictReady, setDictReady] = useState(false);
    const [tab, setTab] = useState('invoices');

    // Load the shared dictionary for the session-resolved locale — the
    // endpoint is public so the standalone portal (no LocaleProvider)
    // translates with the same en/ar JSON files as the admin app.
    useEffect(() => {
        const code = window.__CRM_LOCALE__ || 'en';
        if (code === 'en') { setDictionary('en', {}); setDictReady(true); return; }
        axios.get(`lang/api/dictionary/${code}`)
            .then((r) => {
                setDictionary(code, r.data?.strings || {});
                document.documentElement.dir = r.data?.dir || 'ltr';
            })
            .catch(() => setDictionary('en', {}))
            .finally(() => setDictReady(true));
    }, []);

    useEffect(() => {
        axios.get('crm/api/portal/me')
            .then((r) => setContact(r.data.data))
            .catch(() => {})
            .finally(() => setChecked(true));
    }, []);

    const logout = useCallback(async () => {
        try { await axios.post('crm/api/portal/logout'); } catch (e) {}
        setContact(null);
    }, []);

    if (!checked || !dictReady) return <div className="min-h-screen flex items-center justify-center text-gray-400">{t('Loading…')}</div>;
    if (!contact) return <Login onLogin={setContact} />;

    const tabs = [
        { key: 'invoices', label: t('Invoices') },
        { key: 'ledger', label: t('Statement') },
        { key: 'followups', label: t('Follow-ups') },
        { key: 'profile', label: t('Profile') },
    ];

    return (
        <div className="min-h-screen">
            <header className="bg-white border-b">
                <div className="max-w-5xl mx-auto px-4 py-3 flex items-center justify-between">
                    <div>
                        <h1 className="font-semibold text-gray-900">{t('Client Portal')}</h1>
                        <p className="text-xs text-gray-500">{contact.company_name || `${contact.first_name || ''} ${contact.last_name || ''}`.trim()}</p>
                    </div>
                    <button onClick={logout} className="text-sm text-gray-500 hover:text-gray-800">{t('Sign out')}</button>
                </div>
            </header>
            <main className="max-w-5xl mx-auto px-4 py-6 space-y-4">
                <div className="flex gap-1">
                    {tabs.map((t) => (
                        <button key={t.key} onClick={() => setTab(t.key)}
                            className={`px-3 py-1.5 rounded-lg text-sm font-medium ${tab === t.key ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 border'}`}>
                            {t.label}
                        </button>
                    ))}
                </div>
                <div className="bg-white rounded-xl border p-4">
                    {tab === 'invoices' && <Invoices />}
                    {tab === 'ledger' && <Ledger />}
                    {tab === 'followups' && <Followups />}
                    {tab === 'profile' && <Profile contact={contact} />}
                </div>
            </main>
        </div>
    );
}

createRoot(document.getElementById('crm-portal-root')).render(<App />);
