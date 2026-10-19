import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Calendar, ChevronLeft, ChevronRight, X } from 'lucide-react';
import { parseDateOnlyValue, useDateFormatter } from './useDateFormatter';
import { useTheme } from './ThemeProvider';

const monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const weekdayNames = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'];
const PANEL_WIDTH = 320;
const YEARS_PER_PAGE = 12;

function toMonthStart(date) {
    return new Date(date.getFullYear(), date.getMonth(), 1);
}

function toYearPageStart(year) {
    return Math.floor(year / YEARS_PER_PAGE) * YEARS_PER_PAGE;
}

function isSelectable(dateStr, minDate, maxDate) {
    if (minDate && dateStr < minDate) return false;
    if (maxDate && dateStr > maxDate) return false;
    return true;
}

function monthHasSelectableDates(viewMonth, minDate, maxDate, toDateInputValue) {
    const monthStart = toDateInputValue(new Date(viewMonth.getFullYear(), viewMonth.getMonth(), 1));
    const monthEnd = toDateInputValue(new Date(viewMonth.getFullYear(), viewMonth.getMonth() + 1, 0));
    if (minDate && monthEnd < minDate) return false;
    if (maxDate && monthStart > maxDate) return false;
    return true;
}

function yearHasSelectableDates(year, minDate, maxDate, toDateInputValue) {
    const yearStart = toDateInputValue(new Date(year, 0, 1));
    const yearEnd = toDateInputValue(new Date(year, 11, 31));
    if (minDate && yearEnd < minDate) return false;
    if (maxDate && yearStart > maxDate) return false;
    return true;
}

function HeaderButton({ active = false, onClick, children, isDark }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className={`px-3 py-1.5 rounded-lg text-sm font-semibold transition-colors ${
                active
                    ? 'bg-indigo-600 text-white'
                    : isDark
                        ? 'text-white hover:bg-slate-700'
                        : 'text-gray-700 hover:bg-gray-100'
            }`}
        >
            {children}
        </button>
    );
}

function DayGrid({ viewMonth, selectedDate, minDate, maxDate, isDark, toDateInputValue, onSelect }) {
    const daysInMonth = new Date(viewMonth.getFullYear(), viewMonth.getMonth() + 1, 0).getDate();
    const firstDay = new Date(viewMonth.getFullYear(), viewMonth.getMonth(), 1).getDay();

    return (
        <>
            <div className="grid grid-cols-7 gap-1 mb-2">
                {weekdayNames.map((d) => (
                    <div key={d} className={`text-center text-xs font-medium py-1 ${isDark ? 'text-slate-500' : 'text-gray-400'}`}>{d}</div>
                ))}
            </div>

            <div className="grid grid-cols-7 gap-1">
                {Array.from({ length: firstDay }).map((_, i) => (
                    <div key={`empty-${i}`} />
                ))}
                {Array.from({ length: daysInMonth }).map((_, i) => {
                    const day = i + 1;
                    const dateStr = toDateInputValue(new Date(viewMonth.getFullYear(), viewMonth.getMonth(), day));
                    const selected = dateStr === selectedDate;
                    const selectable = isSelectable(dateStr, minDate, maxDate);
                    return (
                        <button
                            key={day}
                            type="button"
                            onClick={() => selectable && onSelect(dateStr)}
                            disabled={!selectable}
                            className={`text-center text-sm py-2 rounded transition ${
                                selected
                                    ? 'bg-indigo-600 text-white font-medium'
                                    : selectable
                                        ? isDark
                                            ? 'text-slate-300 hover:bg-slate-700'
                                            : 'text-gray-600 hover:bg-gray-100'
                                        : isDark
                                            ? 'text-slate-600 cursor-not-allowed'
                                            : 'text-gray-300 cursor-not-allowed'
                            }`}
                        >
                            {day}
                        </button>
                    );
                })}
            </div>
        </>
    );
}

function MonthGrid({ viewMonth, minDate, maxDate, isDark, toDateInputValue, onSelectMonth }) {
    return (
        <div className="grid grid-cols-3 gap-2 pt-1">
            {monthNames.map((name, monthIndex) => {
                const monthDate = new Date(viewMonth.getFullYear(), monthIndex, 1);
                const selected = monthIndex === viewMonth.getMonth();
                const selectable = monthHasSelectableDates(monthDate, minDate, maxDate, toDateInputValue);
                return (
                    <button
                        key={name}
                        type="button"
                        disabled={!selectable}
                        onClick={() => selectable && onSelectMonth(monthIndex)}
                        className={`px-3 py-3 rounded-lg text-sm transition ${
                            selected
                                ? 'bg-indigo-600 text-white font-medium'
                                : selectable
                                    ? isDark
                                        ? 'text-slate-300 hover:bg-slate-700'
                                        : 'text-gray-600 hover:bg-gray-100'
                                    : isDark
                                        ? 'text-slate-600 cursor-not-allowed'
                                        : 'text-gray-300 cursor-not-allowed'
                        }`}
                    >
                        {name.slice(0, 3)}
                    </button>
                );
            })}
        </div>
    );
}

function YearGrid({ yearPageStart, selectedYear, minDate, maxDate, isDark, toDateInputValue, onSelectYear }) {
    return (
        <div className="grid grid-cols-3 gap-2 pt-1">
            {Array.from({ length: YEARS_PER_PAGE }).map((_, i) => {
                const year = yearPageStart + i;
                const selected = year === selectedYear;
                const selectable = yearHasSelectableDates(year, minDate, maxDate, toDateInputValue);
                return (
                    <button
                        key={year}
                        type="button"
                        disabled={!selectable}
                        onClick={() => selectable && onSelectYear(year)}
                        className={`px-3 py-3 rounded-lg text-sm transition ${
                            selected
                                ? 'bg-indigo-600 text-white font-medium'
                                : selectable
                                    ? isDark
                                        ? 'text-slate-300 hover:bg-slate-700'
                                        : 'text-gray-600 hover:bg-gray-100'
                                    : isDark
                                        ? 'text-slate-600 cursor-not-allowed'
                                        : 'text-gray-300 cursor-not-allowed'
                        }`}
                    >
                        {year}
                    </button>
                );
            })}
        </div>
    );
}

export default function DateChooser({
    value,
    onChange,
    name,
    required = false,
    placeholder = 'Select date',
    disabled = false,
    minDate = '',
    maxDate = '',
    buttonClassName = '',
}) {
    const { theme } = useTheme();
    const isDark = theme === 'dark';
    const { formatDate, formatDateWithDay, toDateInputValue } = useDateFormatter();
    const [open, setOpen] = useState(false);
    const [coords, setCoords] = useState({ top: 0, left: 0 });
    const [viewMode, setViewMode] = useState('day');
    const [viewMonth, setViewMonth] = useState(() => {
        const parsed = parseDateOnlyValue(value) || new Date();
        return toMonthStart(parsed);
    });
    const [yearPageStart, setYearPageStart] = useState(() => {
        const parsed = parseDateOnlyValue(value) || new Date();
        return toYearPageStart(parsed.getFullYear());
    });
    const buttonRef = useRef(null);
    const panelRef = useRef(null);

    useEffect(() => {
        const parsed = parseDateOnlyValue(value);
        if (!parsed) return;
        setViewMonth(toMonthStart(parsed));
        setYearPageStart(toYearPageStart(parsed.getFullYear()));
    }, [value]);

    useLayoutEffect(() => {
        if (!open || !buttonRef.current) return;
        const rect = buttonRef.current.getBoundingClientRect();
        let left = rect.left;
        if (left + PANEL_WIDTH > window.innerWidth - 8) {
            left = Math.max(8, window.innerWidth - PANEL_WIDTH - 8);
        }

        const panelHeight = panelRef.current?.offsetHeight || 360;
        let top = rect.bottom + 8;
        if (top + panelHeight > window.innerHeight - 8) {
            const aboveTop = rect.top - panelHeight - 8;
            top = aboveTop >= 8 ? aboveTop : Math.max(8, window.innerHeight - panelHeight - 8);
        }

        setCoords({ top, left });
    }, [open, viewMode]);

    useEffect(() => {
        if (!open) return undefined;
        const handleClickOutside = (e) => {
            if (
                buttonRef.current && !buttonRef.current.contains(e.target)
                && panelRef.current && !panelRef.current.contains(e.target)
            ) {
                setViewMode('day');
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, [open]);

    const handleSelectDate = (dateStr) => {
        onChange?.(dateStr);
        setViewMode('day');
        setOpen(false);
    };

    const handleSelectMonth = (monthIndex) => {
        setViewMonth((prev) => new Date(prev.getFullYear(), monthIndex, 1));
        setViewMode('day');
    };

    const handleSelectYear = (year) => {
        setViewMonth((prev) => new Date(year, prev.getMonth(), 1));
        setYearPageStart(toYearPageStart(year));
        setViewMode('month');
    };

    const handleClear = (e) => {
        e?.stopPropagation();
        onChange?.('');
        setViewMode('day');
        setOpen(false);
    };

    const handleToday = () => {
        const today = toDateInputValue(new Date());
        if (!isSelectable(today, minDate, maxDate)) return;
        onChange?.(today);
        const parsed = parseDateOnlyValue(today) || new Date();
        setViewMonth(toMonthStart(parsed));
        setYearPageStart(toYearPageStart(parsed.getFullYear()));
        setViewMode('day');
        setOpen(false);
    };

    const handlePrev = () => {
        if (viewMode === 'day') {
            setViewMonth((prev) => new Date(prev.getFullYear(), prev.getMonth() - 1, 1));
            return;
        }
        if (viewMode === 'month') {
            setViewMonth((prev) => new Date(prev.getFullYear() - 1, prev.getMonth(), 1));
            return;
        }
        setYearPageStart((prev) => prev - YEARS_PER_PAGE);
    };

    const handleNext = () => {
        if (viewMode === 'day') {
            setViewMonth((prev) => new Date(prev.getFullYear(), prev.getMonth() + 1, 1));
            return;
        }
        if (viewMode === 'month') {
            setViewMonth((prev) => new Date(prev.getFullYear() + 1, prev.getMonth(), 1));
            return;
        }
        setYearPageStart((prev) => prev + YEARS_PER_PAGE);
    };

    const displayText = value ? formatDate(value) : placeholder;
    const selectedYear = viewMonth.getFullYear();
    const yearRangeLabel = `${yearPageStart} - ${yearPageStart + YEARS_PER_PAGE - 1}`;

    return (
        <div className="relative">
            {(name || required) && (
                <input
                    type="date"
                    tabIndex={-1}
                    aria-hidden="true"
                    name={name}
                    value={value || ''}
                    onChange={() => {}}
                    required={required}
                    disabled={disabled}
                    min={minDate || undefined}
                    max={maxDate || undefined}
                    className="absolute h-0 w-0 opacity-0 pointer-events-none"
                />
            )}
            <button
                ref={buttonRef}
                type="button"
                disabled={disabled}
                onClick={() => {
                    if (disabled) return;
                    setOpen((prev) => {
                        const next = !prev;
                        if (!next) setViewMode('day');
                        return next;
                    });
                }}
                className={`w-full flex items-center gap-2 px-3 py-2 border rounded-lg text-sm transition ${
                    disabled
                        ? 'opacity-50 cursor-not-allowed bg-slate-100 dark:bg-slate-800 text-slate-400'
                        : isDark
                            ? 'bg-slate-800 border-slate-700 text-slate-200 hover:bg-slate-700'
                            : 'bg-white border-slate-200 text-slate-700 hover:bg-gray-50'
                } ${buttonClassName}`}
            >
                <Calendar className="w-4 h-4 shrink-0 text-slate-400" />
                <span className={`flex-1 text-left truncate ${value ? '' : (isDark ? 'text-slate-500' : 'text-gray-400')}`}>
                    {displayText}
                </span>
                {value && !disabled && (
                    <X
                        className={`w-4 h-4 shrink-0 ${isDark ? 'text-slate-400 hover:text-slate-200' : 'text-gray-400 hover:text-gray-600'}`}
                        onClick={handleClear}
                    />
                )}
            </button>

            {open && createPortal(
                <div
                    ref={panelRef}
                    style={{ position: 'fixed', top: coords.top, left: coords.left, width: Math.min(PANEL_WIDTH, window.innerWidth - 16), maxHeight: 'calc(100vh - 16px)' }}
                    className={`rounded-xl shadow-2xl border z-[9999] overflow-hidden ${isDark ? 'bg-slate-800 border-slate-700' : 'bg-white border-gray-200'}`}
                >
                    <div className={`px-4 py-3 border-b ${isDark ? 'border-slate-700' : 'border-gray-100'}`}>
                        <div className={`text-sm font-medium ${isDark ? 'text-slate-300' : 'text-gray-500'}`}>Selected date</div>
                        <div className={`text-base font-semibold mt-1 ${isDark ? 'text-white' : 'text-gray-700'}`}>
                            {value ? formatDateWithDay(value) : placeholder}
                        </div>
                    </div>

                    <div className="w-80 p-4">
                        <div className="flex items-center justify-between mb-3">
                            <button
                                type="button"
                                onClick={handlePrev}
                                className={`p-1.5 rounded transition-colors ${isDark ? 'hover:bg-slate-700 text-slate-400' : 'hover:bg-gray-100 text-gray-500'}`}
                            >
                                <ChevronLeft className="w-4 h-4" />
                            </button>

                            <div className="flex items-center gap-2">
                                <HeaderButton active={viewMode === 'month'} onClick={() => setViewMode('month')} isDark={isDark}>
                                    {monthNames[viewMonth.getMonth()]}
                                </HeaderButton>
                                <HeaderButton
                                    active={viewMode === 'year'}
                                    onClick={() => {
                                        setYearPageStart(toYearPageStart(viewMonth.getFullYear()));
                                        setViewMode('year');
                                    }}
                                    isDark={isDark}
                                >
                                    {viewMode === 'year' ? yearRangeLabel : viewMonth.getFullYear()}
                                </HeaderButton>
                            </div>

                            <button
                                type="button"
                                onClick={handleNext}
                                className={`p-1.5 rounded transition-colors ${isDark ? 'hover:bg-slate-700 text-slate-400' : 'hover:bg-gray-100 text-gray-500'}`}
                            >
                                <ChevronRight className="w-4 h-4" />
                            </button>
                        </div>

                        {viewMode === 'day' && (
                            <DayGrid
                                viewMonth={viewMonth}
                                selectedDate={value || ''}
                                minDate={minDate}
                                maxDate={maxDate}
                                isDark={isDark}
                                toDateInputValue={toDateInputValue}
                                onSelect={handleSelectDate}
                            />
                        )}

                        {viewMode === 'month' && (
                            <MonthGrid
                                viewMonth={viewMonth}
                                minDate={minDate}
                                maxDate={maxDate}
                                isDark={isDark}
                                toDateInputValue={toDateInputValue}
                                onSelectMonth={handleSelectMonth}
                            />
                        )}

                        {viewMode === 'year' && (
                            <YearGrid
                                yearPageStart={yearPageStart}
                                selectedYear={selectedYear}
                                minDate={minDate}
                                maxDate={maxDate}
                                isDark={isDark}
                                toDateInputValue={toDateInputValue}
                                onSelectYear={handleSelectYear}
                            />
                        )}
                    </div>

                    <div className={`flex items-center justify-between gap-2 px-4 py-3 border-t ${isDark ? 'border-slate-700' : 'border-gray-100'}`}>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={handleToday}
                                disabled={!isSelectable(toDateInputValue(new Date()), minDate, maxDate)}
                                className={`px-3 py-2 text-sm rounded-lg transition disabled:opacity-40 disabled:cursor-not-allowed ${isDark ? 'text-slate-300 hover:bg-slate-700' : 'text-gray-600 hover:bg-gray-100'}`}
                            >
                                Today
                            </button>
                            <button
                                type="button"
                                onClick={handleClear}
                                disabled={!value}
                                className={`px-3 py-2 text-sm rounded-lg transition disabled:opacity-40 disabled:cursor-not-allowed ${isDark ? 'text-slate-300 hover:bg-slate-700' : 'text-gray-600 hover:bg-gray-100'}`}
                            >
                                Clear
                            </button>
                        </div>
                        <button
                            type="button"
                            onClick={() => {
                                setViewMode('day');
                                setOpen(false);
                            }}
                            className={`px-3 py-2 text-sm rounded-lg transition border ${isDark ? 'text-red-400 border-red-700 hover:bg-red-900/20' : 'text-red-600 border-red-300 hover:bg-red-50'}`}
                        >
                            Close
                        </button>
                    </div>
                </div>,
                document.body
            )}
        </div>
    );
}
