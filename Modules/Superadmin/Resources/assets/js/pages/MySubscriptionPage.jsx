import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Crown, CheckCircle, Upload, AlertTriangle, Landmark } from 'lucide-react';
import { Button, Modal, FormLabel, useToast, useCurrencyFormatter, useDateFormatter, sanitizeHtml, useLiveRefresh, useT } from '@shared';

const STATUS_META = {
    live: { cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    trial: { cls: 'bg-sky-100 text-sky-700 dark:bg-sky-900/30 dark:text-sky-400' },
    grace: { cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    pending: { cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    expired: { cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    none: { cls: 'bg-slate-100 text-slate-500 dark:bg-slate-700 dark:text-slate-400' },
};

function UsageBar({ label, used, limit, t, format }) {
    const fmt = format || ((v) => v);
    if (limit === null || limit === undefined) {
        return (
            <div className="flex items-center justify-between text-sm">
                <span className="text-slate-600 dark:text-slate-300">{label}</span>
                <span className="text-slate-500 dark:text-slate-400">{fmt(used)} · {t('unlimited')}</span>
            </div>
        );
    }
    const pct = Math.min((used / Math.max(limit, 1)) * 100, 100);
    const over = used >= limit;
    return (
        <div>
            <div className="flex items-center justify-between text-sm">
                <span className="text-slate-600 dark:text-slate-300">{label}</span>
                <span className={over ? 'font-medium text-red-600 dark:text-red-400' : 'text-slate-500 dark:text-slate-400'}>
                    {fmt(used)} / {fmt(limit)}
                </span>
            </div>
            <div className="mt-1 h-1.5 rounded-full bg-slate-100 dark:bg-slate-700">
                <div className={`h-1.5 rounded-full ${over ? 'bg-red-500' : 'bg-indigo-500'}`} style={{ width: `${pct}%` }} />
            </div>
        </div>
    );
}

/**
 * Tenant billing page — current plan, usage vs limits, package checkout
 * with coupon, and offline payment-proof upload.
 */
export default function MySubscriptionPage() {
    const toast = useToast();
    const { formatAmount } = useCurrencyFormatter();
    const { formatDate } = useDateFormatter();
    const t = useT();
    const INTERVAL_LABELS = { month: t('month'), year: t('year') };

    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);
    const [checkout, setCheckout] = useState(null); // package being purchased
    const [coupon, setCoupon] = useState('');
    const [couponInfo, setCouponInfo] = useState(null);
    const [reference, setReference] = useState('');
    const [note, setNote] = useState('');
    const [proof, setProof] = useState(null);
    const [busy, setBusy] = useState(false);

    const load = useCallback(({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        axios.get('superadmin/api/my/subscription')
            .then((res) => setData(res.data.data))
            .catch(() => { if (!silent) toast.error(t('Failed to load subscription')); })
            .finally(() => { if (!silent) setLoading(false); });
    }, [toast]);

    useEffect(() => { load(); }, [load]);
    useLiveRefresh(() => load({ silent: true }));

    const applyCoupon = async () => {
        try {
            const res = await axios.post('superadmin/api/coupons/apply', { code: coupon, package_id: checkout.id });
            setCouponInfo(res.data.data);
        } catch (e) {
            setCouponInfo(null);
            toast.error(e.response?.data?.message || t('Invalid coupon'));
        }
    };

    const submitCheckout = async () => {
        setBusy(true);
        try {
            const fd = new FormData();
            fd.append('package_id', checkout.id);
            if (coupon) fd.append('coupon', coupon);
            if (reference) fd.append('reference', reference);
            if (note) fd.append('note', note);
            if (proof) fd.append('proof', proof);
            const res = await axios.post('superadmin/api/my/checkout', fd);
            toast.success(res.data.message);
            setCheckout(null);
            setCoupon(''); setCouponInfo(null); setReference(''); setNote(''); setProof(null);
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Checkout failed'));
        } finally {
            setBusy(false);
        }
    };

    const uploadProof = async (paymentId, file) => {
        const fd = new FormData();
        fd.append('proof', file);
        try {
            const res = await axios.post(`superadmin/api/my/payments/${paymentId}/proof`, fd);
            toast.success(res.data.message);
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Upload failed'));
        }
    };

    if (loading) return <div className="py-16 text-center text-sm text-slate-400">{t('Loading…')}</div>;
    if (!data) return null;

    // Package/subscription prices are billed in the platform currency
    // (sa_settings.billing_currency) — not the tenant's company currency.
    const billing = data.billing_currency || 'USD';
    const bill = (v) => `${billing} ${formatAmount(v)}`;

    const sub = data.subscription;
    const meta = STATUS_META[data.status] || STATUS_META.none;
    const metaLabel = {
        live: t('Active'), trial: t('Trial'), grace: t('Grace period'),
        pending: t('Awaiting payment review'), expired: t('Expired'), none: t('No subscription'),
    }[data.status] || t('No subscription');
    const end = sub?.status === 'trial' ? sub?.trial_ends_at : sub?.ends_at;
    const pendingPayment = (sub?.payments || []).find((p) => p.status === 'pending');

    const inputCls = 'w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100';

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-100 dark:bg-amber-900/30">
                    <Crown className="h-5 w-5 text-amber-600 dark:text-amber-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('My Subscription')}</h2>
                    <p className="mt-1 text-sm text-gray-500 dark:text-slate-400">{t('Your plan, usage and billing.')}</p>
                </div>
            </div>

            {(data.status === 'expired' || data.status === 'grace') && (
                <div className="flex items-center gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-700 dark:bg-amber-900/20 dark:text-amber-300">
                    <AlertTriangle className="h-4 w-4 flex-shrink-0" />
                    {data.status === 'grace'
                        ? t('Your subscription has expired and is in its grace period — renew now to keep making changes.')
                        : t('Your subscription has expired. Renew to continue using the system.')}
                </div>
            )}

            <div className="grid gap-4 lg:grid-cols-2">
                {/* Current plan */}
                <div className="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-700 dark:bg-slate-900">
                    <div className="flex items-center justify-between">
                        <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200">{t('Current Plan')}</h3>
                        <span className={`rounded-full px-2.5 py-0.5 text-xs font-medium ${meta.cls}`}>{metaLabel}</span>
                    </div>
                    {sub ? (
                        <div className="mt-4 space-y-2 text-sm">
                            <div className="flex justify-between"><span className="text-slate-500 dark:text-slate-400">{t('Package')}</span><span className="font-medium text-slate-800 dark:text-slate-100">{sub.package?.name}</span></div>
                            <div className="flex justify-between"><span className="text-slate-500 dark:text-slate-400">{t('Price')}</span><span className="text-slate-800 dark:text-slate-100">{bill(sub.package?.price)} / {INTERVAL_LABELS[sub.package?.interval] || sub.package?.interval || ''}</span></div>
                            {end && <div className="flex justify-between"><span className="text-slate-500 dark:text-slate-400">{sub.status === 'trial' ? t('Trial ends') : t('Renews until')}</span><span className="text-slate-800 dark:text-slate-100">{formatDate(end)}</span></div>}
                            {Number(sub.discount_amount) > 0 && <div className="flex justify-between"><span className="text-slate-500 dark:text-slate-400">{t('Discount applied')}</span><span className="text-slate-800 dark:text-slate-100">−{bill(sub.discount_amount)}</span></div>}
                        </div>
                    ) : (
                        <p className="mt-4 text-sm text-slate-500 dark:text-slate-400">{t('No subscription on record — choose a package below.')}</p>
                    )}

                    {pendingPayment && (
                        <div className="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm dark:border-amber-800 dark:bg-amber-900/20">
                            <p className="font-medium text-amber-800 dark:text-amber-300">{t('Payment pending review — {amount}', { amount: bill(pendingPayment.amount) })}</p>
                            <p className="mt-0.5 text-xs text-amber-700 dark:text-amber-400">
                                {t('Your payment request is pending approval by the administrator. Once verified, your subscription will be activated automatically.')}
                            </p>
                            {!pendingPayment.proof_path ? (
                                <label className="mt-2 inline-flex cursor-pointer items-center gap-2 text-xs text-indigo-600 hover:underline dark:text-indigo-400">
                                    <Upload className="h-3.5 w-3.5" /> {t('Upload payment proof')}
                                    <input type="file" accept="image/jpeg,image/png,application/pdf" className="hidden"
                                        onChange={(e) => e.target.files?.[0] && uploadProof(pendingPayment.id, e.target.files[0])} />
                                </label>
                            ) : (
                                <p className="mt-1 text-xs text-slate-500 dark:text-slate-400">{t('Proof uploaded — awaiting review.')}</p>
                            )}
                        </div>
                    )}
                </div>

                {/* Usage vs limits */}
                <div className="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-700 dark:bg-slate-900">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200">{t('Usage')}</h3>
                    <div className="mt-4 space-y-4">
                        {[
                            { key: 'branch', label: t('Branches'), limitKey: 'branch_limit' },
                            { key: 'user', label: t('Users'), limitKey: 'user_limit' },
                            { key: 'product', label: t('Products'), limitKey: 'product_limit' },
                            { key: 'storage', label: t('Storage'), limitKey: 'storage_limit_mb', format: (v) => `${v} MB` },
                        ].map(({ key, label, limitKey, format }) => (
                            <UsageBar key={key} t={t} label={label} used={data.usage?.[key] ?? 0} limit={sub?.package?.[limitKey]} format={format} />
                        ))}
                    </div>
                </div>
            </div>

            {/* Package picker */}
            <div>
                <h3 className="mb-3 text-sm font-semibold text-slate-700 dark:text-slate-200">
                    {sub ? t('Change plan') : t('Choose a plan')}
                </h3>
                <div className="grid gap-4 md:grid-cols-3">
                    {(data.packages || []).map((pkg) => {
                        const current = sub?.package_id === pkg.id;
                        return (
                            <div key={pkg.id}
                                className={`rounded-xl border p-5 ${current ? 'border-indigo-400 bg-indigo-50/50 dark:border-indigo-600 dark:bg-indigo-900/10' : 'border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-900'}`}>
                                <div className="flex items-center justify-between">
                                    <h4 className="font-semibold text-slate-800 dark:text-white">{pkg.name}</h4>
                                    {current && <CheckCircle className="h-4 w-4 text-indigo-500" />}
                                </div>
                                <p className="mt-1 text-2xl font-bold text-slate-800 dark:text-white">
                                    {bill(pkg.price)}
                                    <span className="text-sm font-normal text-slate-400"> / {INTERVAL_LABELS[pkg.interval] || pkg.interval}</span>
                                </p>
                                <p className="mt-1 min-h-[2.5rem] text-xs text-slate-500 dark:text-slate-400">{pkg.description}</p>
                                <ul className="mt-2 space-y-1 text-xs text-slate-500 dark:text-slate-400">
                                    <li>{t('Branches: {v}', { v: pkg.branch_limit ?? t('unlimited') })}</li>
                                    <li>{t('Users: {v}', { v: pkg.user_limit ?? t('unlimited') })}</li>
                                    <li>{t('Products: {v}', { v: pkg.product_limit ?? t('unlimited') })}</li>
                                    <li>{t('Invoices / cycle: {v}', { v: pkg.invoice_limit ?? t('unlimited') })}</li>
                                    <li>{t('Storage: {v}', { v: pkg.storage_limit_mb ? `${pkg.storage_limit_mb} MB` : t('unlimited') })}</li>
                                </ul>
                                <Button variant={current ? 'secondary' : 'primary'} size="sm" className="mt-4 w-full"
                                    disabled={current || !data.payment_settings?.offline_enabled}
                                    title={!data.payment_settings?.offline_enabled ? t('Offline payments are currently disabled') : undefined}
                                    onClick={() => { setCheckout(pkg); setCoupon(''); setCouponInfo(null); setReference(''); setNote(''); setProof(null); }}>
                                    {(() => {
                                        if (current) return t('Current plan');
                                        if (sub?.package) {
                                            if (Number(pkg.price) > Number(sub.package.price)) return t('Upgrade subscription');
                                            if (Number(pkg.price) < Number(sub.package.price)) return t('Downgrade subscription');
                                        }
                                        return t('Select');
                                    })()}
                                </Button>
                            </div>
                        );
                    })}
                </div>
            </div>

            {/* Checkout modal */}
            <Modal isOpen={!!checkout} onClose={() => setCheckout(null)} title={t('Checkout — {name}', { name: checkout?.name })} size="md">
                {checkout && (
                    <div className="space-y-4">
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">{t('Package price')}</span>
                            <span className="font-medium text-slate-800 dark:text-slate-100">{bill(checkout.price)} / {checkout.interval}</span>
                        </div>
                        {data.payment_settings?.offline_instructions && (
                            <div className="rounded-lg border border-indigo-200 bg-indigo-50/50 p-3 dark:border-indigo-800 dark:bg-indigo-900/10">
                                <div className="mb-1 flex items-center gap-1.5 text-xs font-semibold text-indigo-700 dark:text-indigo-300">
                                    <Landmark className="h-3.5 w-3.5" /> {t('Payment instructions')}
                                </div>
                                <div className="prose prose-sm max-w-none text-sm text-slate-700 dark:prose-invert dark:text-slate-300"
                                    dangerouslySetInnerHTML={{ __html: sanitizeHtml(data.payment_settings.offline_instructions) }} />
                            </div>
                        )}
                        <div className="flex gap-2">
                            <input className={`${inputCls} font-mono uppercase`} placeholder={t('Coupon code')}
                                value={coupon} onChange={(e) => { setCoupon(e.target.value.toUpperCase()); setCouponInfo(null); }} />
                            <Button variant="secondary" size="sm" disabled={!coupon} onClick={applyCoupon}>{t('Apply')}</Button>
                        </div>
                        {couponInfo && (
                            <div className="rounded-lg bg-green-50 px-3 py-2 text-sm text-green-700 dark:bg-green-900/20 dark:text-green-400">
                                {t('Coupon applied — total {total} (saved {discount})', { total: bill(couponInfo.total), discount: bill(couponInfo.discount) })}
                            </div>
                        )}
                        <div>
                            <FormLabel>{t('Transaction reference / ID (optional)')}</FormLabel>
                            <input className={inputCls} value={reference} onChange={(e) => setReference(e.target.value)}
                                placeholder={t('Bank slip no., transaction id…')} />
                        </div>
                        <div>
                            <FormLabel>{t('Upload receipt / proof of payment (optional — image or PDF)')}</FormLabel>
                            <input type="file" accept="image/jpeg,image/png,application/pdf" onChange={(e) => setProof(e.target.files?.[0] || null)}
                                className="mt-1 w-full text-sm text-slate-600 dark:text-slate-300" />
                        </div>
                        <div>
                            <FormLabel>{t('Notes / comments (optional)')}</FormLabel>
                            <textarea rows={2} className={inputCls} value={note} onChange={(e) => setNote(e.target.value)}
                                placeholder={t('Anything the administrator should know about this payment…')} />
                        </div>
                        <div className="flex justify-end gap-2 pt-2">
                            <Button variant="secondary" onClick={() => setCheckout(null)}>{t('Cancel')}</Button>
                            <Button variant="primary" disabled={busy} onClick={submitCheckout}>
                                {busy ? t('Submitting…') : t('Submit for approval')}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>
        </div>
    );
}
