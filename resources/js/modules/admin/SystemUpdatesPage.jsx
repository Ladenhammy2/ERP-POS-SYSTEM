import React, { useEffect, useState } from 'react';
import { Rocket, Tag, Package, Calendar } from 'lucide-react';
import { useDateFormatter, useT } from '../../components/shared';
import { getAppVersion } from '../../native/appVersion';
import { SYSTEM_UPDATES, UPDATE_TONES } from './systemUpdates';

export default function SystemUpdatesPage() {
    const { formatDate } = useDateFormatter();
    const t = useT();
    const [appVersion, setAppVersion] = useState('');

    useEffect(() => {
        getAppVersion().then(setAppVersion);
    }, []);

    const releases = SYSTEM_UPDATES;
    const latest = releases[0];

    if (releases.length === 0) {
        return (
            <div className="flex flex-col items-center justify-center py-24 text-center">
                <Package className="h-10 w-10 text-slate-300 dark:text-slate-600 mb-3" />
                <p className="text-sm text-slate-500 dark:text-slate-400">{t('No release notes published yet.')}</p>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            <div className="relative overflow-hidden rounded-2xl bg-gradient-to-br from-[#00b4a0] via-[#00a394] to-[#007d6e] text-white">
                <div className="absolute -right-12 -top-12 w-44 h-44 rounded-full bg-white/10" />
                <div className="absolute right-10 -bottom-10 w-28 h-28 rounded-full bg-white/10" />
                <div className="relative p-6 sm:p-8 flex items-center gap-5">
                    <div className="w-14 h-14 rounded-2xl bg-white/15 backdrop-blur-sm flex items-center justify-center flex-shrink-0 shadow-lg">
                        <Rocket className="w-7 h-7" />
                    </div>
                    <div className="min-w-0">
                        <p className="text-lg sm:text-xl font-bold tracking-tight">
                            {t("You're on version {v}", { v: appVersion || latest.version })}
                        </p>
                        <p className="text-sm text-white/80 mt-0.5">
                            {t('{n} release(s) published', { n: releases.length })}
                            {latest?.date ? ` — ${t('latest {date}', { date: formatDate(latest.date) })}` : ''}
                        </p>
                    </div>
                </div>
            </div>

            <div className="relative">
                <div className="absolute left-[21px] top-3 bottom-3 w-px bg-slate-200 dark:bg-slate-700 hidden sm:block" />

                <div className="space-y-6">
                    {releases.map((release, idx) => (
                        <div key={release.version} className="relative sm:pl-14">
                            <div className="hidden sm:flex absolute left-2.5 top-8 w-[18px] h-[18px] items-center justify-center">
                                <span className={`w-3.5 h-3.5 rounded-full ring-4 ring-white dark:ring-slate-950 ${idx === 0 ? 'bg-[#00b4a0]' : 'bg-slate-300 dark:bg-slate-600'}`} />
                            </div>

                            <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-100 dark:border-slate-800 shadow-sm overflow-hidden">
                                <div className="h-1 bg-blue-500" />
                                <div className="p-5 sm:p-6">
                                    <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                                        <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-[13px] font-bold bg-[#00b4a0]/10 text-[#00b4a0] dark:bg-[#00b4a0]/20">
                                            <Tag className="w-3.5 h-3.5" />
                                            v{release.version}
                                        </span>
                                        {idx === 0 && (
                                            <span className="px-2.5 py-1 rounded-full text-[11px] font-bold uppercase tracking-wide bg-blue-600 text-white">
                                                {t('Latest')}
                                            </span>
                                        )}
                                        {release.date && (
                                            <span className="inline-flex items-center gap-1.5 text-[12px] text-slate-400 dark:text-slate-500 ml-auto">
                                                <Calendar className="w-3.5 h-3.5" />
                                                {formatDate(release.date)}
                                            </span>
                                        )}
                                    </div>

                                    <h2 className="mt-3 text-base sm:text-lg font-semibold text-slate-800 dark:text-white">
                                        {t(release.title)}
                                    </h2>
                                    {release.summary && (
                                        <p className="mt-1 text-sm text-slate-500 dark:text-slate-400 leading-relaxed">
                                            {t(release.summary)}
                                        </p>
                                    )}

                                    <div className="mt-5 grid gap-3 sm:grid-cols-2">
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
                            </div>
                        </div>
                    ))}
                </div>
            </div>
        </div>
    );
}
