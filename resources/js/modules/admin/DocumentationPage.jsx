import React, { useEffect, useMemo, useState } from 'react';
import { BookOpen, CheckCircle, Info, ListTree, ScrollText, ZoomIn } from 'lucide-react';
import { DOC_TOPICS } from './docs/documentationContent';
import { useT } from '../../components/shared';

function DocFigure({ image, caption, onZoom, t }) {
    return (
        <figure className="mt-5">
            <button
                type="button"
                onClick={() => onZoom({ src: image, caption })}
                className="group relative block w-full rounded-xl border border-slate-200 dark:border-slate-700 overflow-hidden bg-slate-50 dark:bg-slate-800/50 cursor-zoom-in focus:outline-none focus:ring-2 focus:ring-[#00b4a0]/60"
                aria-label={t('Enlarge screenshot — {caption}', { caption })}
            >
                <img
                    src={image}
                    alt={t(caption)}
                    loading="lazy"
                    className="block w-full"
                />
                <span className="absolute inset-0 flex items-center justify-center bg-slate-950/0 group-hover:bg-slate-950/25 transition-colors">
                    <span className="opacity-0 group-hover:opacity-100 transition-opacity inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-white/95 dark:bg-slate-900/95 text-xs font-semibold text-slate-700 dark:text-slate-200 shadow-lg">
                        <ZoomIn className="w-3.5 h-3.5" />
                        {t('Click to enlarge')}
                    </span>
                </span>
            </button>
            <figcaption className="mt-2 flex items-start gap-2 text-xs text-slate-400 dark:text-slate-500 leading-relaxed">
                <Info className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                <span>{t(caption)}</span>
            </figcaption>
        </figure>
    );
}

function SectionCard({ section, index, onZoom, t }) {
    const SectionIcon = section.icon;
    return (
        <section
            id={`doc-sec-${section.id}`}
            className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-100 dark:border-slate-800 shadow-sm overflow-hidden scroll-mt-24"
        >
            <div className="h-1 bg-blue-500" />
            <div className="p-5 sm:p-6">
                <div className="flex items-center gap-3">
                    <span className="w-7 h-7 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center text-xs font-bold text-slate-500 dark:text-slate-400 flex-shrink-0">
                        {index + 1}
                    </span>
                    <span className="w-8 h-8 rounded-lg bg-[#00b4a0]/10 dark:bg-[#00b4a0]/20 flex items-center justify-center flex-shrink-0">
                        <SectionIcon className="w-4 h-4 text-[#00b4a0]" />
                    </span>
                    <h3 className="text-base font-semibold text-slate-800 dark:text-white">
                        {t(section.title)}
                    </h3>
                </div>

                {section.intro && (
                    <p className="mt-4 text-sm text-slate-500 dark:text-slate-400 leading-relaxed">
                        {t(section.intro)}
                    </p>
                )}

                {section.bullets?.length > 0 && (
                    <ul className="mt-4 space-y-2.5">
                        {section.bullets.map((b, i) => (
                            <li key={i} className="flex gap-2.5 text-[13px] text-slate-600 dark:text-slate-300 leading-relaxed">
                                <span className="mt-[7px] w-1.5 h-1.5 rounded-full flex-shrink-0 bg-[#00b4a0]" />
                                <span>
                                    <span className="font-semibold text-slate-700 dark:text-slate-200">{t(b.label)}</span>
                                    {' — '}{t(b.text)}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}

                {section.image && (
                    <DocFigure image={section.image} caption={section.caption} onZoom={onZoom} t={t} />
                )}

                {section.tip && (
                    <div className="mt-5 flex gap-3 rounded-xl bg-amber-50 dark:bg-amber-500/10 border border-amber-100 dark:border-amber-500/20 px-4 py-3">
                        <Info className="w-4 h-4 text-amber-500 dark:text-amber-400 flex-shrink-0 mt-0.5" />
                        <p className="text-[13px] text-amber-800 dark:text-amber-200 leading-relaxed">
                            <span className="font-semibold">{t('Tip:')} </span>{t(section.tip)}
                        </p>
                    </div>
                )}
            </div>
        </section>
    );
}

export default function DocumentationPage() {
    const t = useT();
    const [topicId, setTopicId] = useState(DOC_TOPICS[0]?.id);
    const [activeSection, setActiveSection] = useState(null);
    const [zoomed, setZoomed] = useState(null);

    const topic = useMemo(
        () => DOC_TOPICS.find((t) => t.id === topicId) || DOC_TOPICS[0],
        [topicId],
    );
    const TopicIcon = topic?.icon;

    // Scrollspy — highlight the outline entry for the section in view.
    useEffect(() => {
        const nodes = topic.sections
            .map((s) => document.getElementById(`doc-sec-${s.id}`))
            .filter(Boolean);
        if (nodes.length === 0) return undefined;
        const observer = new IntersectionObserver(
            (entries) => {
                for (const entry of entries) {
                    if (entry.isIntersecting) {
                        setActiveSection(entry.target.id.replace('doc-sec-', ''));
                    }
                }
            },
            { rootMargin: '-25% 0px -65% 0px' },
        );
        nodes.forEach((n) => observer.observe(n));
        return () => observer.disconnect();
    }, [topic]);

    // Escape closes the lightbox.
    useEffect(() => {
        if (!zoomed) return undefined;
        const onKey = (e) => { if (e.key === 'Escape') setZoomed(null); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [zoomed]);

    if (!topic) {
        return (
            <div className="flex flex-col items-center justify-center py-24 text-center">
                <BookOpen className="h-10 w-10 text-slate-300 dark:text-slate-600 mb-3" />
                <p className="text-sm text-slate-500 dark:text-slate-400">{t('No guides published yet.')}</p>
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
                        <BookOpen className="w-7 h-7" />
                    </div>
                    <div className="min-w-0">
                        <p className="text-lg sm:text-xl font-bold tracking-tight">{t('Documentation')}</p>
                        <p className="text-sm text-white/80 mt-0.5">
                            {t('Step-by-step guides to every screen — {n} guide(s) published', { n: DOC_TOPICS.length })}
                        </p>
                    </div>
                </div>
            </div>

            <div className="lg:grid lg:grid-cols-[250px_minmax(0,1fr)] lg:gap-6 lg:items-start space-y-6 lg:space-y-0">
                <aside className="lg:sticky lg:top-4 space-y-4">
                    <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-100 dark:border-slate-800 shadow-sm overflow-hidden">
                        <div className="h-1 bg-blue-500" />
                        <div className="p-4">
                            <p className="px-1 text-[11px] font-bold uppercase tracking-wider text-slate-400 dark:text-slate-500 flex items-center gap-1.5">
                                <ScrollText className="w-3.5 h-3.5" />
                                {t('Guides')}
                            </p>
                            <nav className="mt-3 space-y-1">
                                {DOC_TOPICS.map((tp) => {
                                    const TIcon = tp.icon;
                                    const active = tp.id === topic.id;
                                    return (
                                        <button
                                            key={tp.id}
                                            type="button"
                                            onClick={() => { setTopicId(tp.id); setActiveSection(null); window.scrollTo({ top: 0, behavior: 'smooth' }); }}
                                            className={`w-full flex items-center gap-2.5 px-3 py-2 rounded-lg text-sm font-medium transition-colors ${
                                                active
                                                    ? 'bg-[#00b4a0]/10 text-[#00b4a0] dark:bg-[#00b4a0]/20'
                                                    : 'text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800/60'
                                            }`}
                                        >
                                            <TIcon className="w-4 h-4 flex-shrink-0" />
                                            <span className="truncate">{t(tp.nav)}</span>
                                        </button>
                                    );
                                })}
                            </nav>
                        </div>
                    </div>

                    <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-100 dark:border-slate-800 shadow-sm overflow-hidden">
                        <div className="h-1 bg-blue-500" />
                        <div className="p-4">
                            <p className="px-1 text-[11px] font-bold uppercase tracking-wider text-slate-400 dark:text-slate-500 flex items-center gap-1.5">
                                <ListTree className="w-3.5 h-3.5" />
                                {t('On this page')}
                            </p>
                            <nav className="mt-3 space-y-0.5 max-h-[50vh] overflow-y-auto">
                                {topic.sections.map((s, i) => {
                                    const active = s.id === activeSection;
                                    return (
                                        <button
                                            key={s.id}
                                            type="button"
                                            onClick={() => document.getElementById(`doc-sec-${s.id}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' })}
                                            className={`w-full flex items-center gap-2 px-2.5 py-1.5 rounded-lg text-[13px] text-left transition-colors ${
                                                active
                                                    ? 'bg-[#00b4a0]/10 text-[#00b4a0] dark:bg-[#00b4a0]/20 font-semibold'
                                                    : 'text-slate-500 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800/60 hover:text-slate-700 dark:hover:text-slate-200'
                                            }`}
                                        >
                                            <span className={`w-5 h-5 rounded flex items-center justify-center text-[10px] font-bold flex-shrink-0 ${active ? 'bg-[#00b4a0]/15' : 'bg-slate-100 dark:bg-slate-800'}`}>
                                                {i + 1}
                                            </span>
                                            <span className="truncate">{t(s.title)}</span>
                                        </button>
                                    );
                                })}
                            </nav>
                        </div>
                    </div>
                </aside>

                <div className="space-y-6 min-w-0">
                    <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-100 dark:border-slate-800 shadow-sm overflow-hidden">
                        <div className="h-1 bg-blue-500" />
                        <div className="p-5 sm:p-6">
                            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                                <span className="w-10 h-10 rounded-xl bg-[#00b4a0]/10 dark:bg-[#00b4a0]/20 flex items-center justify-center flex-shrink-0">
                                    <TopicIcon className="w-5 h-5 text-[#00b4a0]" />
                                </span>
                                <div className="min-w-0">
                                    <h2 className="text-lg font-semibold text-slate-800 dark:text-white">{t(topic.title)}</h2>
                                    <p className="text-xs text-slate-400 dark:text-slate-500">{t(topic.tagline)}</p>
                                </div>
                                {topic.menuPath && (
                                    <span className="ml-auto inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                                        {t(topic.menuPath)}
                                    </span>
                                )}
                            </div>
                            <p className="mt-4 text-sm text-slate-500 dark:text-slate-400 leading-relaxed">
                                {t(topic.intro)}
                            </p>
                            {topic.hero?.image && (
                                <DocFigure image={topic.hero.image} caption={topic.hero.caption} onZoom={setZoomed} t={t} />
                            )}
                        </div>
                    </div>

                    {topic.sections.map((section, i) => (
                        <SectionCard key={section.id} section={section} index={i} onZoom={setZoomed} t={t} />
                    ))}

                    {topic.footer?.items?.length > 0 && (
                        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-100 dark:border-slate-800 shadow-sm overflow-hidden">
                            <div className="h-1 bg-blue-500" />
                            <div className="p-5 sm:p-6">
                                <h3 className="text-base font-semibold text-slate-800 dark:text-white">{t(topic.footer.title)}</h3>
                                <ul className="mt-4 space-y-2.5">
                                    {topic.footer.items.map((item, i) => (
                                        <li key={i} className="flex gap-2.5 text-[13px] text-slate-600 dark:text-slate-300 leading-relaxed">
                                            <CheckCircle className="w-4 h-4 text-[#00b4a0] flex-shrink-0 mt-0.5" />
                                            <span>{t(item)}</span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        </div>
                    )}
                </div>
            </div>

            {zoomed && (
                <div
                    className="fixed inset-0 z-[80] bg-slate-950/85 backdrop-blur-sm flex flex-col items-center justify-center p-4 cursor-zoom-out"
                    onClick={() => setZoomed(null)}
                    role="dialog"
                    aria-modal="true"
                    aria-label={t('Screenshot preview')}
                >
                    <img
                        src={zoomed.src}
                        alt={zoomed.caption}
                        className="max-w-full max-h-[86vh] object-contain rounded-xl shadow-2xl"
                    />
                    {zoomed.caption && (
                        <p className="mt-3 max-w-3xl text-center text-xs text-slate-300 leading-relaxed px-4">
                            {t(zoomed.caption)}
                        </p>
                    )}
                    <span className="mt-4 text-[11px] uppercase tracking-wider text-slate-400">{t('Click anywhere or press Esc to close')}</span>
                </div>
            )}
        </div>
    );
}
