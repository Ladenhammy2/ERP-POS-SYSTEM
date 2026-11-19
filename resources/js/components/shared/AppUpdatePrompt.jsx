import React from 'react';
import { Download, Smartphone } from 'lucide-react';
import Modal from './Modal';
import Button from './Button';

/**
 * "Update available" — shown on native when the installed APK's versionCode
 * trails the server's app-version.json manifest (see native/appUpdate.js).
 * "Update now" hands the APK URL to the system browser via window.open —
 * the same mechanism printDoc/ReceiptPrintModal rely on — where Android's
 * download → install flow takes over. The same signing key makes it an
 * in-place update, no data lost. "Update later" dismisses for the session;
 * the prompt returns on the next login until the APK is updated.
 * `update.mandatory` (server set minVersionCode above the installed build)
 * drops the Later button so the only path is the download.
 */
export default function AppUpdatePrompt({ update, onClose }) {
    if (!update) return null;
    const mandatory = !!update.mandatory;

    const download = () => {
        window.open(update.apkUrl, '_blank');
        onClose?.();
    };

    return (
        <Modal
            isOpen
            onClose={onClose}
            size="sm"
            title={mandatory ? 'Update required' : `Update available — v${update.version}`}
            closeOnOverlayClick={!mandatory}
            footer={
                <div className="flex justify-end gap-2">
                    {!mandatory && (
                        <Button variant="ghost" onClick={onClose}>
                            Update later
                        </Button>
                    )}
                    <Button icon={Download} onClick={download}>
                        Update now
                    </Button>
                </div>
            }
        >
            <div className="flex items-start gap-3">
                <div className="w-10 h-10 rounded-xl bg-[#00b4a0]/10 text-[#00b4a0] flex items-center justify-center flex-shrink-0">
                    <Smartphone className="w-5 h-5" />
                </div>
                <p className="text-sm text-slate-600 dark:text-slate-300 leading-relaxed">
                    {mandatory
                        ? `This version of Sehacore is no longer supported. Install v${update.version} to continue.`
                        : `A newer version of Sehacore (v${update.version}) is ready. Updating keeps your data and takes under a minute.`}
                </p>
            </div>
        </Modal>
    );
}
