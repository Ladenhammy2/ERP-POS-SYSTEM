import React from 'react';
import { Modal } from '../../../components/shared';
import ViewPurchaseOrderPage from './ViewPurchaseOrderPage';
import { t } from '@app/lib/translate';

/**
 * Read-only purchase order view inside a shared Modal — reuses
 * ViewPurchaseOrderPage so the modal shows the same layout as the
 * standalone view page.
 */
export default function PurchaseOrderViewModal({ isOpen, onClose, purchaseOrderId, permissions = [] }) {
    return (
        <Modal isOpen={isOpen} onClose={onClose} title="Purchase Order Details" size="full">
            {purchaseOrderId ? (
                <ViewPurchaseOrderPage
                    purchaseOrderId={purchaseOrderId}
                    onCancel={onClose}
                    backLabel="Close"
                    permissions={permissions}
                />
            ) : null}
        </Modal>
    );
}
