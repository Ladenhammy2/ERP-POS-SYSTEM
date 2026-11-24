import React from 'react';
import { Modal } from '../../../components/shared';
import ViewSalePage from './ViewSalePage';
import { t } from '@app/lib/translate';

/**
 * Read-only sale view inside a shared Modal — reuses ViewSalePage so the
 * modal shows the same layout as the standalone view page.
 */
export default function SaleViewModal({ isOpen, onClose, saleId, permissions = [] }) {
    return (
        <Modal isOpen={isOpen} onClose={onClose} title="Sale Details" size="full">
            {saleId ? (
                <ViewSalePage
                    saleId={saleId}
                    onCancel={onClose}
                    backLabel="Close"
                    permissions={permissions}
                />
            ) : null}
        </Modal>
    );
}
