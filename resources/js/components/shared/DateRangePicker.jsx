import React, { useState, useRef, useEffect, useLayoutEffect, useCallback, useMemo } from 'react';
import { createPortal } from 'react-dom';
import { Calendar, ChevronLeft, ChevronRight, ArrowRight, X, Sun, Moon } from 'lucide-react';
import { useDateFormatter, formatDateValue } from './useDateFormatter';
import { useLocale, useT } from './LocaleProvider';
import { useMediaQuery } from './useMediaQuery';

const presets = [
    { label: t('Today'), getRange: () => { const t = new Date(); return [t, t]; } },
    { label: t('Yesterday'), getRange: () => { const t = new Date(); t.setDate(t.getDate() - 1); return [t, t]; } },
    { label: t('This Week'), getRange: () => { const n = new Date(); const s = new Date(n); s.setDate(n.getDate() - n.getDay()); return [s, n]; } },
    { label: t('Last Week'), getRange: () => { const n = new Date(); const thisWeekStart = new Date(n); thisWeekStart.setDate(n.getDate() - n.getDay()); const s = new Date(thisWeekStart); s.setDate(thisWeekStart.getDate() - 7); const e = new Date(thisWeekStart); e.setDate(thisWeekStart.getDate() - 1); return [s, e]; } },
    { label: t('This Month'), getRange: () => { const n = new Date(); const s = new Date(n.getFullYear(), n.getMonth(), 1); return [s, n]; } },
    { label: t('Last Month'), getRange: () => { const n = new Date(); const s = new Date(n.getFullYear(), n.getMonth() - 1, 1); const e = new Date(n.getFullYear(), n.getMonth(), 0); return [s, e]; } },
];

function MonthCalendar({ viewMonth, setViewMonth, tempStart, tempEnd, onDayClick, canGoPrev = true, canGoNext = true, isDark, toDateInputValue, names, digitsFn, isRtl }) {
    const daysInMonth = new Date(viewMonth.getFullYear(), viewMonth.getMonth() + 1, 0).getDate();
    const firstDay = new Date(viewMonth.getFullYear(), viewMonth.getMonth(), 1).getDay();
    const PrevIcon = isRtl ? ChevronRight : ChevronLeft;
    const NextIcon = isRtl ? ChevronLeft : ChevronRight;

    return (
        <div className="w-full sm:w-[300px] shrink-0 p-4 sm:p-6">
            <div className="flex items-center justify-between mb-4">
                <button
                    onClick={() => canGoPrev && setViewMonth(new Date(viewMonth.getFullYear(), viewMonth.getMonth() - 1, 1))}
                    className={`p-1.5 rounded transition-colors duration-300 ${canGoPrev ? (isDark ? 'hover:bg-slate-700' : 'hover:bg-gray-100') : 'opacity-0 cursor-default'}`}
                    disabled={!canGoPrev}
                >
                    <PrevIcon className={`w-5 h-5 transition-colors duration-300 ${isDark ? 'text-slate-400' : 'text-gray-500'}`} />
                </button>
                <span className={`text-base font-semibold transition-colors duration-300 ${isDark ? 'text-white' : 'text-gray-700'}`}>
                    {names.monthsLong[viewMonth.getMonth()]} {digitsFn(viewMonth.getFullYear())}
                </span>
                <button
                    onClick={() => canGoNext && setViewMonth(new Date(viewMonth.getFullYear(), viewMonth.getMonth() + 1, 1))}
                    className={`p-1.5 rounded transition-colors duration-300 ${canGoNext ? (isDark ? 'hover:bg-slate-700' : 'hover:bg-gray-100') : 'opacity-0 cursor-default'}`}
                    disabled={!canGoNext}
                >
                    <NextIcon className={`w-5 h-5 transition-colors duration-300 ${isDark ? 'text-slate-400' : 'text-gray-500'}`} />
                </button>
            </div>

            <div className="grid grid-cols-7 gap-1.5 mb-2">
                {names.daysShort.map((d) => (
                    <div key={d} className={`text-center text-xs font-medium py-1.5 transition-colors duration-300 ${isDark ? 'text-slate-500' : 'text-gray-400'}`}>{d}</div>
                ))}
            </div>

            <div className="grid grid-cols-7 gap-1.5">
                {Array.from({ length: firstDay }).map((_, i) => (
                    <div key={`empty-${i}`} />
                ))}
                {Array.from({ length: daysInMonth }).map((_, i) => {
                    const day = i + 1;
                    const dateStr = toDateInputValue(new Date(viewMonth.getFullYear(), viewMonth.getMonth(), day));
                    const isStart = dateStr === tempStart;
                    const isEnd = dateStr === tempEnd;
                    const isInRange = tempStart && tempEnd && dateStr > tempStart && dateStr < tempEnd;
                    return (
                        <button
                            key={day}
                            onClick={() => onDayClick(dateStr)}
                            className={`text-center text-sm py-2.5 rounded transition ${
                                isStart || isEnd
                                    ? 'bg-[#00b4a0] text-white font-medium'
                                    : isInRange
                                    ? isDark ? 'bg-[#00b4a0]/20 text-teal-300' : 'bg-[#00b4a0]/10 text-teal-700'
                                    : isDark ? 'text-slate-300 hover:bg-slate-700' : 'text-gray-600 hover:bg-gray-100'
                            }`}
                        >
                            {digitsFn(day)}
                        </button>
                    );
                })}
            </div>
        </div>
    );
}

const CALENDAR_WIDTH = 300;
const PRESETS_WIDTH = 192;

export default function DateRangePicker({ startDate, endDate, onChange, presetsEnabled = true, buttonClassName = '' }) {
    const isMobile = useMediaQuery('(max-width: 767px)');
    const { toDateInputValue, names, digitsFn } = useDateFormatter();
    const { isRtl } = useLocale();
    const t = useT();
    const fmtOpts = useMemo(() => ({ names, digitsFn }), [names, digitsFn]);
    // MonthCalendar calls this directly — identity when digitsFn is null (en).
    const digits = useMemo(() => digitsFn || ((s) => String(s)), [digitsFn]);
    const formatDateDisplay = (val) => formatDateValue(val, 'M j, Y', fmtOpts);
    const formatDateHeader = (val) => formatDateValue(val, 'F j, Y', fmtOpts);
    const [open, setOpen] = useState(false);
    const [tempStart, setTempStart] = useState(startDate || '');
    const [tempEnd, setTempEnd] = useState(endDate || '');
    const [leftMonth, setLeftMonth] = useState(new Date());
    const [rightMonth, setRightMonth] = useState(() => {
        const n = new Date();
        return new Date(n.getFullYear(), n.getMonth() + 1, 1);
    });
    const [coords, setCoords] = useState({ top: 0, left: 0 });
    const [isDark, setIsDark] = useState(() => {
        const savedTheme = localStorage.getItem('theme');
        return savedTheme === 'dark';
    });
    const ref = useRef(null);
    const panelRef = useRef(null);
    const buttonRef = useRef(null);

    useEffect(() => {
        localStorage.setItem('theme', isDark ? 'dark' : 'light');
    }, [isDark]);

    const PANEL_WIDTH = CALENDAR_WIDTH * 2 + (presetsEnabled ? PRESETS_WIDTH : 0) + 2;

    useEffect(() => {
        setTempStart(startDate || '');
        setTempEnd(endDate || '');
    }, [startDate, endDate]);

    useLayoutEffect(() => {
        if (!open || !buttonRef.current) return;
        const rect = buttonRef.current.getBoundingClientRect();
        let left = rect.right - PANEL_WIDTH;
        if (left < 8) left = 8;
        if (left + PANEL_WIDTH > window.innerWidth - 8) {
            left = Math.max(8, window.innerWidth - PANEL_WIDTH - 8);
        }

        const panelHeight = panelRef.current?.offsetHeight || 480;
        let top = rect.bottom + 8;
        if (top + panelHeight > window.innerHeight - 8) {
            const aboveTop = rect.top - panelHeight - 8;
            top = aboveTop >= 8 ? aboveTop : Math.max(8, window.innerHeight - panelHeight - 8);
        }

        setCoords({ top, left });
    }, [open]);

    useEffect(() => {
        function handleClickOutside(e) {
            if (
                buttonRef.current && !buttonRef.current.contains(e.target) &&
                panelRef.current && !panelRef.current.contains(e.target)
            ) {
                setOpen(false);
            }
        }
        if (open) document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, [open]);

    const applyPreset = useCallback((preset) => {
        const [s, e] = preset.getRange();
        setTempStart(toDateInputValue(s));
        setTempEnd(toDateInputValue(e));
        setLeftMonth(new Date(s.getFullYear(), s.getMonth(), 1));
        setRightMonth(new Date(e.getFullYear(), e.getMonth(), 1));
    }, [toDateInputValue]);

    const handleDayClick = (dateStr) => {
        if (!tempStart || (tempStart && tempEnd)) {
            setTempStart(dateStr);
            setTempEnd('');
        } else if (dateStr < tempStart) {
            setTempStart(dateStr);
        } else {
            setTempEnd(dateStr);
        }
    };

    const handleApply = () => {
        onChange(tempStart, tempEnd);
        setOpen(false);
    };

    const handleClear = () => {
        setTempStart('');
        setTempEnd('');
        onChange('', '');
        setOpen(false);
    };

    const displayText = (startDate && endDate)
        ? `${formatDateDisplay(startDate)} - ${formatDateDisplay(endDate)}`
        : t('Select date range');

    return (
        <div className="relative" ref={ref}>
            <button
                ref={buttonRef}
                onClick={() => setOpen(!open)}
                className={`inline-flex items-center gap-2 px-3 py-1.5 sm:px-4 sm:py-2 border rounded-lg text-xs sm:text-sm transition-colors duration-300 ${isDark ? 'bg-slate-800 border-slate-600 text-slate-300 hover:bg-slate-700' : 'bg-white border-gray-300 text-gray-700 hover:bg-gray-50'} ${buttonClassName}`}
            >
                <Calendar className="w-4 h-4 text-[#00b4a0] transition-colors duration-300" />
                <span className={(!startDate || !endDate) ? (isDark ? 'text-slate-500' : 'text-gray-400') : ''}>{displayText}</span>
                {startDate && endDate && (
                    <X
                        className={`w-4 h-4 transition-colors duration-300 ${isDark ? 'text-slate-400 hover:text-slate-200' : 'text-gray-400 hover:text-gray-600'}`}
                        onClick={(e) => {
                            e.stopPropagation();
                            handleClear();
                        }}
                    />
                )}
            </button>

            {open && createPortal(
                <div
                    ref={panelRef}
                    style={isMobile
                        ? { position: 'fixed', left: 0, right: 0, bottom: 0, top: 'auto', width: '100%', maxHeight: '90vh' }
                        : { position: 'fixed', top: coords.top, left: coords.left, width: PANEL_WIDTH, maxHeight: 'calc(100vh - 16px)' }}
                    className={`${isMobile ? 'rounded-t-2xl border-t border-x-0 border-b-0' : 'rounded-xl border'} shadow-2xl z-[9999] flex flex-col overflow-y-auto transition-colors duration-300 ${isDark ? 'bg-slate-800 border-slate-700' : 'bg-white border-gray-200'}`}
                >
                    {/* Header with selected dates */}
                    <div className={`flex items-center justify-between gap-3 sm:gap-5 px-4 sm:px-8 py-3 sm:py-4 border-b transition-colors duration-300 ${isDark ? 'border-slate-700' : 'border-gray-100'}`}>
                        <div className="flex items-center gap-3 sm:gap-5 min-w-0">
                            <span className={`text-sm sm:text-lg truncate transition-colors duration-300 ${isDark ? 'text-white' : 'text-gray-700'}`}>{tempStart ? formatDateHeader(tempStart) : t('Start date')}</span>
                            <ArrowRight className={`w-4 h-4 sm:w-5 sm:h-5 flex-shrink-0 transition-colors duration-300 rtl:rotate-180 ${isDark ? 'text-slate-400' : 'text-gray-400'}`} />
                            <span className={`text-sm sm:text-lg truncate transition-colors duration-300 ${isDark ? 'text-white' : 'text-gray-700'}`}>{tempEnd ? formatDateHeader(tempEnd) : t('End date')}</span>
                        </div>
                        <button
                            onClick={() => setIsDark(!isDark)}
                            className={`p-2 rounded-full transition-colors duration-300 ${isDark ? 'bg-slate-700 hover:bg-slate-600 text-yellow-400' : 'bg-gray-100 hover:bg-gray-200 text-gray-600'}`}
                        >
                            {isDark ? <Sun className="w-5 h-5" /> : <Moon className="w-5 h-5" />}
                        </button>
                    </div>

                    <div className="flex flex-row flex-nowrap">
                        <MonthCalendar
                            viewMonth={leftMonth}
                            setViewMonth={setLeftMonth}
                            tempStart={tempStart}
                            tempEnd={tempEnd}
                            onDayClick={handleDayClick}
                            canGoPrev={true}
                            canGoNext={true}
                            isDark={isDark}
                            toDateInputValue={toDateInputValue}
                            names={names}
                            digitsFn={digits}
                            isRtl={isRtl}
                        />
                        {!isMobile && (
                            <>
                                <div className={`border-s transition-colors duration-300 ${isDark ? 'border-slate-700' : 'border-gray-100'}`} />
                                <MonthCalendar
                                    viewMonth={rightMonth}
                                    setViewMonth={setRightMonth}
                                    tempStart={tempStart}
                                    tempEnd={tempEnd}
                                    onDayClick={handleDayClick}
                                    canGoPrev={true}
                                    canGoNext={true}
                                    isDark={isDark}
                                    toDateInputValue={toDateInputValue}
                                    names={names}
                                    digitsFn={digits}
                                    isRtl={isRtl}
                                />
                            </>
                        )}

                        {presetsEnabled && !isMobile && (
                            <div className={`w-48 shrink-0 border-s p-4 flex flex-col gap-1.5 transition-colors duration-300 ${isDark ? 'border-slate-700' : 'border-gray-100'}`}>
                                {presets.map((p) => (
                                    <button
                                        key={p.label}
                                        onClick={() => applyPreset(p)}
                                        className={`text-start px-4 py-2.5 text-sm rounded-lg transition ${
                                            isDark
                                                ? 'text-slate-300 hover:bg-slate-700 hover:text-white'
                                                : 'text-gray-600 hover:bg-[#e6fffb] hover:text-[#00b4a0]'
                                        }`}
                                    >
                                        {t(p.label)}
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>

                    {presetsEnabled && isMobile && (
                        <div className={`flex gap-2 px-4 pb-3 overflow-x-auto border-t pt-3 transition-colors duration-300 ${isDark ? 'border-slate-700' : 'border-gray-100'}`}>
                            {presets.map((p) => (
                                <button
                                    key={p.label}
                                    onClick={() => applyPreset(p)}
                                    className={`shrink-0 px-3.5 py-2 text-xs font-medium rounded-full border transition ${
                                        isDark
                                            ? 'text-slate-300 border-slate-600 hover:bg-slate-700'
                                            : 'text-gray-600 border-gray-300 hover:bg-[#e6fffb] hover:text-[#00b4a0] hover:border-[#00b4a0]/40'
                                    }`}
                                >
                                    {t(p.label)}
                                </button>
                            ))}
                        </div>
                    )}

                    <div className={`flex items-center justify-between gap-2 px-4 sm:px-6 py-3 sm:py-4 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:pb-4 border-t transition-colors duration-300 ${isDark ? 'border-slate-700' : 'border-gray-100'}`}>
                        <button
                            onClick={handleClear}
                            disabled={!tempStart && !tempEnd}
                            className={`px-5 py-2.5 text-sm rounded-lg transition disabled:opacity-40 disabled:cursor-not-allowed disabled:hover:bg-transparent ${
                                isDark
                                    ? 'text-slate-400 hover:bg-slate-700 disabled:hover:bg-transparent'
                                    : 'text-gray-500 hover:bg-gray-100 disabled:hover:bg-transparent'
                            }`}
                        >
                            {t('Clear')}
                        </button>
                        <div className="flex items-center gap-2">
                            <button
                                onClick={() => setOpen(false)}
                                className={`px-5 py-2.5 text-sm rounded-lg transition border ${isDark ? 'text-red-400 border-red-700 hover:bg-red-900/20' : 'text-red-600 border-red-300 hover:bg-red-50'}`}
                            >
                                {t('Cancel')}
                            </button>
                            <button
                                onClick={handleApply}
                                className="px-5 py-2.5 text-sm bg-[#00b4a0] hover:bg-[#009d8b] text-white rounded-lg transition"
                            >
                                {t('Apply')}
                            </button>
                        </div>
                    </div>
                </div>,
                document.body
            )}
        </div>
    );
}
