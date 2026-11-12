import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import { useCurrencyFormatter, useDateFormatter, useLiveRefresh } from '../../components/shared';
import Button from '../../components/shared/Button';
import Modal from '../../components/shared/Modal';
import { StatusBadge, PriorityBadge, statusLabels } from '../hrmbot/delivery/components/deliveryStatus';
import { ArrowLeft, Truck, MapPin, User, Phone, DollarSign, Calendar, ClipboardList, Ban } from 'lucide-react';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none';

function InfoRow({ icon: Icon, label, value }) {
    return (
        <div className="flex items-start gap-2 py-1.5">
            <Icon className="w-4 h-4 text-gray-400 mt-0.5 flex-shrink-0" />
            <div>
                <div className="text-xs text-gray-400 dark:text-slate-500">{label}</div>
                <div className="text-sm text-gray-700 dark:text-slate-300 break-words">{value || <span className="text-gray-400">—</span>}</div>
            </div>
        </div>
    );
}

function TrackingTimeline({ trackings, formatDateTime }) {
    if (!trackings || trackings.length === 0) {
        return <p className="text-sm text-gray-400 dark:text-slate-500">No tracking history yet.</p>;
    }

    return (
        <div className="space-y-0">
            {trackings.map((t, idx) => {
                const isLast = idx === trackings.length - 1;
                return (
                    <div key={t.id || idx} className="flex gap-3">
                        <div className="flex flex-col items-center">
                            <div className={`w-3 h-3 rounded-full ${isLast ? 'bg-indigo-600' : 'bg-gray-300 dark:bg-slate-600'}`} />
                            {!isLast && <div className="w-0.5 flex-1 bg-gray-200 dark:bg-slate-700 min-h-[24px]" />}
                        </div>
                        <div className="pb-4 flex-1">
                            <div className="flex items-center gap-2">
                                <span className="text-sm font-medium text-gray-800 dark:text-slate-200">
                                    {statusLabels[t.status] || t.status}
                                </span>
                                <span className="text-xs text-gray-400 dark:text-slate-500">
                                    {t.changed_at ? formatDateTime(t.changed_at) : ''}
                                </span>
                            </div>
                            {t.notes && (
                                <p className="text-xs text-gray-500 dark:text-slate-400 mt-0.5 break-words">{t.notes}</p>
                            )}
                            {t.changer && (
                                <p className="text-xs text-gray-400 dark:text-slate-500 mt-0.5">by {t.changer.name}</p>
                            )}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}

export default function MyDeliveryViewPage({ deliveryId, onBack }) {
    const [delivery, setDelivery] = useState(null);
    const [loading, setLoading] = useState(true);
    const [cancelModal, setCancelModal] = useState(null);
    const [cancelReason, setCancelReason] = useState('');
    const [actionLoading, setActionLoading] = useState(false);
    const toast = useToast();
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDate, formatDateTime } = useDateFormatter();

    const fetchDelivery = useCallback(async ({ silent = false } = {}) => {
        if (!deliveryId) return;
        if (!silent) setLoading(true);
        try {
            const res = await axios.get(`api/self/deliveries/${deliveryId}`);
            setDelivery(res.data.data);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || 'Failed to load delivery');
        } finally {
            if (!silent) setLoading(false);
        }
    }, [deliveryId, toast]);

    useEffect(() => { fetchDelivery(); }, [fetchDelivery]);
    useLiveRefresh(() => fetchDelivery({ silent: true }));

    const handleCancelSubmit = async () => {
        if (!cancelModal) return;
        setActionLoading(true);
        try {
            await axios.post(`api/self/deliveries/${cancelModal.id}/cancel`, { cancellation_reason: cancelReason });
            toast.success('Delivery cancelled');
            setCancelModal(null);
            setCancelReason('');
            fetchDelivery();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to cancel');
        } finally {
            setActionLoading(false);
        }
    };

    if (loading) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">Back to My Deliveries</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">Loading delivery...</p>
            </div>
        );
    }

    if (!delivery) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">Back to My Deliveries</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">Delivery not found.</p>
            </div>
        );
    }

    const canCancel = !['delivered', 'completed', 'cancelled'].includes(delivery.status);

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <Truck className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h2 className="text-xl font-bold text-slate-800 dark:text-white">
                            {delivery.delivery_number}
                        </h2>
                        <p className="text-slate-500 dark:text-slate-400 text-sm mt-1 flex items-center gap-2">
                            {delivery.title || 'Untitled delivery'} · <StatusBadge status={delivery.status} />
                        </p>
                    </div>
                </div>
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">Back to My Deliveries</Button>
            </div>

            {(delivery.rejection_reason || delivery.cancellation_reason) && (
                <div className="rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-900/40 p-3 text-sm text-red-700 dark:text-red-300 space-y-1">
                    {delivery.rejection_reason && <div><strong>Rejected:</strong> {delivery.rejection_reason}</div>}
                    {delivery.cancellation_reason && <div><strong>Cancelled:</strong> {delivery.cancellation_reason}</div>}
                </div>
            )}

            {canCancel && (
                <Button variant="outline" icon={Ban} onClick={() => { setCancelReason(''); setCancelModal(delivery); }}>
                    Cancel Delivery
                </Button>
            )}

            {/* Details */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <div>
                        <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">General</h4>
                        <InfoRow icon={ClipboardList} label="Title" value={delivery.title} />
                        <InfoRow icon={ClipboardList} label="Description" value={delivery.description} />
                        <InfoRow icon={Calendar} label="Requested Date" value={formatDate(delivery.requested_date)} />
                        <div className="flex items-start gap-2 py-1.5">
                            <div className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <div>
                                <div className="text-xs text-gray-400 dark:text-slate-500">Priority</div>
                                <div className="mt-0.5"><PriorityBadge value={delivery.priority} /></div>
                            </div>
                        </div>
                        {delivery.cost !== null && delivery.cost !== undefined && (
                            <InfoRow icon={DollarSign} label="Cost" value={formatCurrency(delivery.cost, delivery.cost_currency)} />
                        )}
                        <InfoRow icon={ClipboardList} label="Invoice Number" value={delivery.invoice_number} />
                        {delivery.invoice_total !== null && delivery.invoice_total !== undefined && (
                            <InfoRow icon={DollarSign} label="Invoice Total" value={formatCurrency(delivery.invoice_total, delivery.cost_currency)} />
                        )}
                        <InfoRow icon={User} label="Requested By" value={delivery.requested_by} />
                        {delivery.notes && <InfoRow icon={ClipboardList} label="Notes" value={delivery.notes} />}
                    </div>

                    <div>
                        <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">Pickup</h4>
                        <InfoRow icon={MapPin} label="Location" value={delivery.pickup_location} />
                        <InfoRow icon={User} label="Contact Name" value={delivery.pickup_contact_name} />
                        <InfoRow icon={Phone} label="Contact Phone" value={delivery.pickup_contact_phone} />

                        <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3 mt-4">Delivery Destination</h4>
                        <InfoRow icon={MapPin} label="Location" value={delivery.delivery_location} />
                        <InfoRow icon={User} label="Contact Name" value={delivery.delivery_contact_name} />
                        <InfoRow icon={Phone} label="Contact Phone" value={delivery.delivery_contact_phone} />
                    </div>
                </div>

                <div className="border-t border-gray-200 dark:border-slate-700 pt-4 mt-4">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">Timestamps</h4>
                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
                        <div>
                            <div className="text-xs text-gray-400 dark:text-slate-500">Dispatched</div>
                            <div className="text-gray-700 dark:text-slate-300">{delivery.dispatched_at ? formatDateTime(delivery.dispatched_at) : '—'}</div>
                        </div>
                        <div>
                            <div className="text-xs text-gray-400 dark:text-slate-500">Delivered</div>
                            <div className="text-gray-700 dark:text-slate-300">{delivery.delivered_at ? formatDateTime(delivery.delivered_at) : '—'}</div>
                        </div>
                        <div>
                            <div className="text-xs text-gray-400 dark:text-slate-500">Completed</div>
                            <div className="text-gray-700 dark:text-slate-300">{delivery.completed_at ? formatDateTime(delivery.completed_at) : '—'}</div>
                        </div>
                        <div>
                            <div className="text-xs text-gray-400 dark:text-slate-500">Approved By</div>
                            <div className="text-gray-700 dark:text-slate-300">{delivery.approver?.name || (delivery.approved_at ? 'Approved' : '—')}</div>
                        </div>
                    </div>
                </div>
            </div>

            {/* E-Signature */}
            {delivery.signature && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">Your Signature</h4>
                    <div className="inline-block rounded-lg border border-gray-200 dark:border-slate-700 overflow-hidden bg-white">
                        <img src={delivery.signature} alt="Your signature" className="max-h-40" />
                    </div>
                    {delivery.requested_by && (
                        <p className="text-xs text-gray-400 dark:text-slate-500 mt-2">Signed by: {delivery.requested_by}</p>
                    )}
                </div>
            )}

            {/* Tracking timeline */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">Tracking History</h4>
                <TrackingTimeline trackings={delivery.trackings} formatDateTime={formatDateTime} />
            </div>

            {/* Cancel modal */}
            {!!cancelModal && (
                <Modal
                    isOpen={!!cancelModal}
                    onClose={() => setCancelModal(null)}
                    title="Cancel Delivery"
                    size="md"
                >
                    <div className="space-y-4">
                        <p className="text-sm text-gray-600 dark:text-slate-400">
                            Cancelling delivery {cancelModal.delivery_number}. This action cannot be undone.
                        </p>
                        <div>
                            <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Cancellation Reason (optional)</label>
                            <textarea value={cancelReason} onChange={(e) => setCancelReason(e.target.value)} rows={3} className={inputClass} placeholder="Reason for cancellation..." />
                        </div>
                        <div className="flex gap-3">
                            <button
                                onClick={handleCancelSubmit}
                                disabled={actionLoading}
                                className="px-4 py-2 bg-red-600 text-white rounded-lg text-sm font-medium hover:bg-red-700 disabled:opacity-50"
                            >
                                {actionLoading ? 'Cancelling...' : 'Cancel Delivery'}
                            </button>
                            <button onClick={() => setCancelModal(null)} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                                Close
                            </button>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
