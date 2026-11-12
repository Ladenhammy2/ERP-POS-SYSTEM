import { Sparkles, TrendingUp, Wrench, ShieldCheck } from 'lucide-react';

// Section tone → icon/chip/bullet styling, shared by the System Updates
// page and the login "what's new" modal so a published update renders
// identically in both places.
export const UPDATE_TONES = {
    new: {
        icon: Sparkles,
        chip: 'bg-teal-50 text-teal-700 dark:bg-teal-500/10 dark:text-teal-300',
        dot: 'bg-teal-500',
    },
    improved: {
        icon: TrendingUp,
        chip: 'bg-blue-50 text-blue-700 dark:bg-blue-500/10 dark:text-blue-300',
        dot: 'bg-blue-500',
    },
    fixed: {
        icon: Wrench,
        chip: 'bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-300',
        dot: 'bg-amber-500',
    },
    security: {
        icon: ShieldCheck,
        chip: 'bg-red-50 text-red-700 dark:bg-red-500/10 dark:text-red-300',
        dot: 'bg-red-500',
    },
};

export const SYSTEM_UPDATES = [
    {
        version: '1.5.0',
        date: '2026-11-12',
        title: 'A sharper look, and a platform-wide security sweep',
        summary: 'The interface gets a consistent polish pass and the POS terminal gains a card-size control — while the superadmin console and Notifications receive their deepest hardening yet.',
        sections: [
            {
                label: 'New',
                tone: 'new',
                items: [
                    'A "what\'s new" card now greets you after sign-in whenever an update is published — once per release, per user.',
                    'POS terminal card-size selector: Small, Medium or Large product cards, remembered per device — Small packs up to 12 columns for dense catalogs.',
                    'Product images can now be uploaded as files with a thumbnail preview — no more pasting image URLs.',
                ],
            },
            {
                label: 'Improved',
                tone: 'improved',
                items: [
                    'A consistent accent strip now runs across the dashboard, section cards and all 24 POS report pages.',
                    'The date-range picker, filter cards, sidebar active item and KPI cards all use the brand palette — no more stray indigo, and the active sidebar entry gets a clear left-edge marker.',
                ],
            },
            {
                label: 'Fixed',
                tone: 'fixed',
                items: [
                    'The sidebar no longer lights up Home and POS Dashboard at the same time.',
                    'Print previews on mobile open reliably again — and when a device truly cannot print, the document opens in another app instead of failing silently.',
                    'Invoice-level discounts now show correctly in the ledger, reports and the Sales list — and discounted or taxed purchase orders can finally reconcile to fully paid.',
                    'Quotation and proforma invoice discounts and order tax are saved properly and carried through to conversion.',
                    'Editing a sale without resending its customer no longer orphans the receivable.',
                    'Company logos center properly on receipts in the app.',
                ],
            },
            {
                label: 'Security',
                tone: 'security',
                items: [
                    'Sensitive superadmin actions now ask for a fresh password before they run — a stolen session alone is no longer enough.',
                    'Every superadmin console change — payments, packages, coupons, settings, broadcasts — is now written to the audit log.',
                    'Notification gateways can no longer be pointed at internal or cloud-metadata addresses, and stored credentials stay masked everywhere they appear.',
                    'Coupon redemptions are race-safe and limited to one per company; payment-proof uploads are sandboxed and old rejected proofs are purged automatically.',
                    'Production now enforces the content-security policy that was previously report-only.',
                ],
            },
        ],
    },
    {
        version: '1.4.2',
        date: '2026-11-11',
        title: 'Bank & cash reconciliation, plus stability hardening',
        summary: 'A full reconciliation workbench lands in Accounting, alongside security and reliability fixes across the platform.',
        sections: [
            {
                label: 'New',
                tone: 'new',
                items: [
                    'Accounting reconciliation: import bank, mobile-money or cash-count statements, match them to journal entries (one statement line can cover many), book differences as write-offs, and confirm — all scoped to your company and branch.',
                    'System Updates and Documentation links added to the sidebar — you are here.',
                ],
            },
            {
                label: 'Improved',
                tone: 'improved',
                items: [
                    'Customer credit limits now default to unlimited — set a limit only where you want one.',
                    'Customer import accepts full contact files and validates cleanly before anything is written.',
                ],
            },
            {
                label: 'Fixed',
                tone: 'fixed',
                items: [
                    'Voiding a journal entry can no longer strand a reconciliation line it was matched to.',
                    'Write-off journals on confirmed statements keep their audit trail instead of silently reopening.',
                ],
            },
            {
                label: 'Security',
                tone: 'security',
                items: [
                    'New installs rotate the first superadmin password on sign-in — no shared default credential survives first login.',
                ],
            },
        ],
    },
];
