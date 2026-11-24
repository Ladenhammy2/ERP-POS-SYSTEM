import React from 'react';
import { Calendar } from 'lucide-react';
import Modal from './Modal';
import Button from './Button';
import { useDateFormatter } from './useDateFormatter';
import { useT } from './LocaleProvider';
import { UPDATE_TONES } from '../../modules/admin/systemUpdates';

/**
 * "What's new" — pops once per user per published update. app.jsx passes
 * the newest SYSTEM_UPDATES entry when user.last_seen_update_version
 * differs; onClose posts api/system-updates/seen so it never re-shows.
 * Sections render with the same UPDATE_TONES chips/dots as the System
 * Updates page so the release reads identically in both places.
 */
export default function WhatsNewModal({ release, onClose }) {
    const { formatDate } = useDateFormatter();
    const t = useT();

    return (
        <Modal
            isOpen={!!release}
            onClose={onClose}
            size="xl"
            title={release ? t("What's new — v{version}", { version: release.version }) : ''}
            footer={
                release ? (
                    <div className="flex justify-end">
                        <Button onClick={onClose}>{t('Got it')}</Button>
                    </div>
                ) : null
            }
        >
            {release && (
                <div>
                    {release.date && (
                        <span className="inline-flex items-center gap-1.5 text-xs text-slate-400 dark:text-slate-500">
                            <Calendar className="w-3.5 h-3.5" />
                            {formatDate(release.date)}
                        </span>
                    )}
                    <h4 className="mt-1.5 text-base font-semibold text-slate-800 dark:text-white">
                        {t(release.title)}
                    </h4>
                    {release.summary && (
                        <p className="mt-1 text-sm text-slate-500 dark:text-slate-400 leading-relaxed">
                            {t(release.summary)}
                        </p>
                    )}

                    <div className="mt-4 grid gap-3 sm:grid-cols-2">
                        {(release.sections || []).map((section) => {
                            const tone = UPDATE_TONES[section.tone] || UPDATE_TONES.new;
                            const SectionIcon = tone.icon;
                            return (
                                <div
                                    key={section.label}
                                    className="rounded-xl bg-slate-50 dark:bg-slate-800/50 border border-slate-100 dark:border-slate-700/50 p-4"
                                >
                                    <span className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold uppercase tracking-wide ${tone.chip}`}>
                                        <SectionIcon className="w-3.5 h-3.5" />
                                        {t(section.label)}
                                    </span>
                                    <ul className="mt-3 space-y-2.5">
                                        {(section.items || []).map((item, i) => (
                                            <li key={i} className="flex gap-2.5 text-[13px] text-slate-600 dark:text-slate-300 leading-relaxed">
                                                <span className={`mt-[7px] w-1.5 h-1.5 rounded-full flex-shrink-0 ${tone.dot}`} />
                                                <span>{t(item)}</span>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            );
                        })}
                    </div>
                </div>
            )}
        </Modal>
    );
}
