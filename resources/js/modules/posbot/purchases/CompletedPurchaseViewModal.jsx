import React from 'react';
import { Modal } from '../../../components/shared';
import ViewCompletedPurchasePage from './ViewCompletedPurchasePage';
import { t } from '@app/lib/translate';

/**
 * Read-only completed purchase view inside a shared Modal — reuses
 * ViewCompletedPurchasePage so the modal shows the same layout as the
 * standalone view page.
 */
export default function CompletedPurchaseViewModal({ isOpen, onClose, purchaseOrderId, permissions = [] }) {
    return (
        <Modal isOpen={isOpen} onClose={onClose} title="Completed Purchase Details" size="full">
            {purchaseOrderId ? (
                <ViewCompletedPurchasePage
                    purchaseOrderId={purchaseOrderId}
                    onCancel={onClose}
                    backLabel="Close"
                    permissions={permissions}
                />
            ) : null}
        </Modal>
    );
}
