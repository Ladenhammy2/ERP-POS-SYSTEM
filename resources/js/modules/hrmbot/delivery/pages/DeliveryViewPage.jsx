import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import {
    useToast, Button, Modal, FormContainer, FormSection,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, useLiveRefresh, useT,
} from '../../../../components/shared';
import { StatusBadge, PriorityBadge, statusLabels } from '../components/deliveryStatus';
import { Truck, PackageCheck, Check, X, Ban, MapPin, User, Phone, DollarSign, Calendar, ClipboardList, Send } from 'lucide-react';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

function InfoRow({ icon: Icon, label, value }) {
    const t = useT();
    return (
        <div className="flex items-start gap-2 py-1.5">
            <Icon className="w-4 h-4 text-gray-400 mt-0.5 flex-shrink-0" />
            <div>
                <div className="text-xs text-gray-400 dark:text-slate-500">{t(label)}</div>
                <div className="text-sm text-gray-700 dark:text-slate-300 break-words">{value || <span className="text-gray-400">—</span>}</div>
            </div>
        </div>
    );
}

function TrackingTimeline({ trackings, formatDateTime }) {
    const t = useT();
    if (!trackings || trackings.length === 0) {
        return <p className="text-sm text-gray-400 dark:text-slate-500">{t('No tracking history yet.')}</p>;
    }

    return (
        <div className="space-y-0">
            {trackings.map((tr, idx) => {
                const isLast = idx === trackings.length - 1;
                return (
                    <div key={tr.id || idx} className="flex gap-3">
                        <div className="flex flex-col items-center">
                            <div className={`w-3 h-3 rounded-full ${isLast ? 'bg-indigo-600' : 'bg-gray-300 dark:bg-slate-600'}`} />
                            {!isLast && <div className="w-0.5 flex-1 bg-gray-200 dark:bg-slate-700 min-h-[24px]" />}
                        </div>
                        <div className="pb-4 flex-1">
                            <div className="flex items-center gap-2">
                                <span className="text-sm font-medium text-gray-800 dark:text-slate-200">
                                    {t(statusLabels[tr.status] || tr.status)}
                                </span>
                                <span className="text-xs text-gray-400 dark:text-slate-500">
                                    {tr.changed_at ? formatDateTime(tr.changed_at) : ''}
                                </span>
                            </div>
                            {tr.notes && (
                                <p className="text-xs text-gray-500 dark:text-slate-400 mt-0.5 break-words">{tr.notes}</p>
                            )}
                            {tr.changer && (
                                <p className="text-xs text-gray-400 dark:text-slate-500 mt-0.5">{t('by {name}', { name: tr.changer.name })}</p>
                            )}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}

export default function DeliveryViewPage({ deliveryId, onBack, permissions = [] }) {
    const [delivery, setDelivery] = useState(null);
    const [loading, setLoading] = useState(true);
    const [actionLoading, setActionLoading] = useState(false);
    const [rejectModal, setRejectModal] = useState(null);
    const [cancelModal, setCancelModal] = useState(null);
    const [rejectReason, setRejectReason] = useState('');
    const [cancelReason, setCancelReason] = useState('');
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDate, formatDateTime } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const fetchDelivery = useCallback(async ({ silent = false } = {}) => {
        if (!deliveryId) return;
        if (!silent) setLoading(true);
        try {
            const res = await axios.get(`api/deliveries/${deliveryId}`);
            setDelivery(res.data.data);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || t('Failed to load delivery'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [deliveryId, toast]);

    useEffect(() => { fetchDelivery(); }, [fetchDelivery]);
    useLiveRefresh(() => fetchDelivery({ silent: true }));

    const doAction = async (url, successMsg, body) => {
        setActionLoading(true);
        try {
            await axios.post(url, body || {});
            toast.success(successMsg);
            setRejectModal(null);
            setCancelModal(null);
            fetchDelivery();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Action failed'));
        } finally {
            setActionLoading(false);
        }
    };

    if (loading) {
        return (
            <FormContainer
                title={t('Delivery Request')}
                description={t('Loading delivery details...')}
                onBack={onBack}
                backLabel={t('Back to Deliveries')}
                loading={true}
            />
        );
    }

    if (!delivery) {
        return (
            <FormContainer
                title={t('Delivery Request')}
                description={t('Delivery not found.')}
                onBack={onBack}
                backLabel={t('Back to Deliveries')}
            />
        );
    }

    return (
        <FormContainer
            title={delivery.delivery_number}
            description={
                <span className="flex items-center gap-2">
                    {delivery.title || t('Untitled delivery')} · <StatusBadge status={delivery.status} />
                </span>
            }
            onBack={onBack}
            backLabel={t('Back to Deliveries')}
        >
            <div className="space-y-4">
                {(delivery.rejection_reason || delivery.cancellation_reason) && (
                    <div className="rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-900/40 p-3 text-sm text-red-700 dark:text-red-300 space-y-1">
                        {delivery.rejection_reason && <div><strong>{t('Rejected:')}</strong> {delivery.rejection_reason}</div>}
                        {delivery.cancellation_reason && <div><strong>{t('Cancelled:')}</strong> {delivery.cancellation_reason}</div>}
                    </div>
                )}

                {/* Action buttons */}
                {['draft', 'rejected'].includes(delivery.status) && permissions.includes('delivery.edit') && (
                    <div className="flex gap-3">
                        <Button variant="primary" icon={Send} loading={actionLoading} onClick={() => doAction(`api/deliveries/${delivery.id}/submit-approval`, t('Delivery submitted for approval'))}>
                            {t('Submit for Approval')}
                        </Button>
                    </div>
                )}
                {delivery.status === 'pending_approval' && permissions.includes('delivery.approve') && (
                    <div className="flex gap-3">
                        <Button variant="primary" icon={Check} loading={actionLoading} onClick={() => doAction(`api/deliveries/${delivery.id}/approve`, t('Delivery approved'))}>
                            {t('Approve')}
                        </Button>
                        <Button variant="secondary" icon={X} onClick={() => { setRejectReason(''); setRejectModal(delivery); }}>
                            {t('Reject')}
                        </Button>
                    </div>
                )}
                {delivery.status === 'approved' && permissions.includes('delivery.fulfill') && (
                    <Button variant="primary" icon={Truck} loading={actionLoading} onClick={() => doAction(`api/deliveries/${delivery.id}/dispatch`, t('Delivery dispatched'))}>
                        {t('Dispatch')}
                    </Button>
                )}
                {delivery.status === 'out_for_delivery' && permissions.includes('delivery.fulfill') && (
                    <Button variant="primary" icon={PackageCheck} loading={actionLoading} onClick={() => doAction(`api/deliveries/${delivery.id}/mark-delivered`, t('Delivery marked as delivered'))}>
                        {t('Mark Delivered')}
                    </Button>
                )}
                {delivery.status === 'delivered' && permissions.includes('delivery.fulfill') && (
                    <Button variant="primary" icon={Check} loading={actionLoading} onClick={() => doAction(`api/deliveries/${delivery.id}/complete`, t('Delivery completed'))}>
                        {t('Complete')}
                    </Button>
                )}
                {!['delivered', 'completed', 'cancelled'].includes(delivery.status) && permissions.includes('delivery.cancel') && (
                    <Button variant="outline" icon={Ban} onClick={() => { setCancelReason(''); setCancelModal(delivery); }}>
                        {t('Cancel Delivery')}
                    </Button>
                )}

                {/* General Information */}
                <FormSection title={t('General Information')} columns={2}>
                    <div>
                        <InfoRow icon={User} label="Employee" value={delivery.employee ? `${delivery.employee.first_name} ${delivery.employee.last_name}` : '—'} />
                    </div>
                    <div>
                        <InfoRow icon={Calendar} label="Requested Date" value={formatDate(delivery.requested_date)} />
                    </div>
                    <div className="sm:col-span-2">
                        <InfoRow icon={ClipboardList} label="Title" value={delivery.title} />
                    </div>
                    <div className="sm:col-span-2">
                        <InfoRow icon={ClipboardList} label="Description" value={delivery.description} />
                    </div>
                    <div>
                        <div className="flex items-start gap-2 py-1.5">
                            <div className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <div>
                                <div className="text-xs text-gray-400 dark:text-slate-500">{t('Priority')}</div>
                                <div className="mt-0.5"><PriorityBadge value={delivery.priority} /></div>
                            </div>
                        </div>
                    </div>
                    <div>
                        {delivery.cost !== null && delivery.cost !== undefined && (
                            <InfoRow icon={DollarSign} label="Cost" value={formatCurrency(delivery.cost, delivery.cost_currency || currencyCode)} />
                        )}
                    </div>
                    <div>
                        <InfoRow icon={ClipboardList} label="Invoice Number" value={delivery.invoice_number} />
                    </div>
                    <div>
                        {delivery.invoice_total !== null && delivery.invoice_total !== undefined && (
                            <InfoRow icon={DollarSign} label="Invoice Total" value={formatCurrency(delivery.invoice_total, delivery.cost_currency || currencyCode)} />
                        )}
                    </div>
                    <div>
                        <InfoRow icon={User} label="Requested By" value={delivery.requested_by} />
                    </div>
                    {delivery.notes && (
                        <div className="sm:col-span-2">
                            <InfoRow icon={ClipboardList} label="Notes" value={delivery.notes} />
                        </div>
                    )}
                </FormSection>

                {/* Pickup & Delivery Details */}
                <FormSection title={t('Pickup & Delivery Details')} columns={2}>
                    <div>
                        <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">{t('Pickup')}</h4>
                        <InfoRow icon={MapPin} label="Location" value={delivery.pickup_location} />
                        <InfoRow icon={User} label="Contact Name" value={delivery.pickup_contact_name} />
                        <InfoRow icon={Phone} label="Contact Phone" value={delivery.pickup_contact_phone} />
                    </div>
                    <div>
                        <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">{t('Delivery Destination')}</h4>
                        <InfoRow icon={MapPin} label="Location" value={delivery.delivery_location} />
                        <InfoRow icon={User} label="Contact Name" value={delivery.delivery_contact_name} />
                        <InfoRow icon={Phone} label="Contact Phone" value={delivery.delivery_contact_phone} />
                    </div>
                </FormSection>

                {/* Timestamps */}
                <FormSection title={t('Timestamps')} columns={4}>
                    <div>
                        <div className="text-xs text-gray-400 dark:text-slate-500">{t('Dispatched')}</div>
                        <div className="text-gray-700 dark:text-slate-300">{delivery.dispatched_at ? formatDateTime(delivery.dispatched_at) : '—'}</div>
                    </div>
                    <div>
                        <div className="text-xs text-gray-400 dark:text-slate-500">{t('Delivered')}</div>
                        <div className="text-gray-700 dark:text-slate-300">{delivery.delivered_at ? formatDateTime(delivery.delivered_at) : '—'}</div>
                    </div>
                    <div>
                        <div className="text-xs text-gray-400 dark:text-slate-500">{t('Completed')}</div>
                        <div className="text-gray-700 dark:text-slate-300">{delivery.completed_at ? formatDateTime(delivery.completed_at) : '—'}</div>
                    </div>
                    <div>
                        <div className="text-xs text-gray-400 dark:text-slate-500">{t('Approved By')}</div>
                        <div className="text-gray-700 dark:text-slate-300">{delivery.approver?.name || (delivery.approved_at ? t('Approved') : '—')}</div>
                    </div>
                </FormSection>

                {/* E-Signature */}
                {delivery.signature && (
                    <FormSection title={t('Requester Signature')} columns={1}>
                        <div className="sm:col-span-2">
                            <div className="inline-block rounded-lg border border-gray-200 dark:border-slate-700 overflow-hidden bg-white">
                                <img src={delivery.signature} alt={t('Requester signature')} className="max-h-40" />
                            </div>
                            {delivery.requested_by && (
                                <p className="text-xs text-gray-400 dark:text-slate-500 mt-2">{t('Signed by: {name}', { name: delivery.requested_by })}</p>
                            )}
                        </div>
                    </FormSection>
                )}

                {/* Tracking History */}
                <FormSection title={t('Tracking History')} columns={1}>
                    <div className="sm:col-span-2">
                        <TrackingTimeline trackings={delivery.trackings} formatDateTime={formatDateTime} />
                    </div>
                </FormSection>

                {/* Reject modal */}
                {!!rejectModal && (
                    <Modal
                        isOpen={!!rejectModal}
                        onClose={() => setRejectModal(null)}
                        title={t('Reject Delivery')}
                        size="md"
                    >
                        <div className="space-y-4">
                            <p className="text-sm text-gray-600 dark:text-slate-400">
                                {t('Reject delivery {num}. The employee can edit and resubmit.', { num: rejectModal.delivery_number })}
                            </p>
                            <div>
                                <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Rejection Reason (optional)')}</label>
                                <textarea value={rejectReason} onChange={(e) => setRejectReason(e.target.value)} rows={3} className={inputClass} placeholder={t('Reason for rejection...')} />
                            </div>
                            <div className="flex gap-3">
                                <Button variant="primary" icon={X} loading={actionLoading} onClick={() => doAction(`api/deliveries/${rejectModal.id}/reject`, t('Delivery rejected'), { rejection_reason: rejectReason })}>
                                    {t('Reject')}
                                </Button>
                                <Button variant="danger_outline" onClick={() => setRejectModal(null)}>{t('Cancel')}</Button>
                            </div>
                        </div>
                    </Modal>
                )}

                {/* Cancel modal */}
                {!!cancelModal && (
                    <Modal
                        isOpen={!!cancelModal}
                        onClose={() => setCancelModal(null)}
                        title={t('Cancel Delivery')}
                        size="md"
                    >
                        <div className="space-y-4">
                            <p className="text-sm text-gray-600 dark:text-slate-400">
                                {t('Cancel delivery {num}. This action cannot be undone.', { num: cancelModal.delivery_number })}
                            </p>
                            <div>
                                <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Cancellation Reason (optional)')}</label>
                                <textarea value={cancelReason} onChange={(e) => setCancelReason(e.target.value)} rows={3} className={inputClass} placeholder={t('Reason for cancellation...')} />
                            </div>
                            <div className="flex gap-3">
                                <Button variant="primary" icon={Ban} loading={actionLoading} onClick={() => doAction(`api/deliveries/${cancelModal.id}/cancel`, t('Delivery cancelled'), { cancellation_reason: cancelReason })}>
                                    {t('Cancel Delivery')}
                                </Button>
                                <Button variant="danger_outline" onClick={() => setCancelModal(null)}>{t('Close')}</Button>
                            </div>
                        </div>
                    </Modal>
                )}
            </div>
        </FormContainer>
    );
}
