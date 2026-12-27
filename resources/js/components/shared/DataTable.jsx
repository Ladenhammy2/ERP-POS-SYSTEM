import React, { useState, useMemo, useEffect, useRef, forwardRef, useImperativeHandle, useCallback } from 'react';
import { Search, FileText, FileSpreadsheet, FileDown, Printer, ArrowUpDown, ArrowUp, ArrowDown, ChevronDown, Columns3, Check, RotateCcw } from 'lucide-react';
import FilterDropdown from './FilterDropdown';
import Pagination from './Pagination';
import { useCompanySettings } from './CompanySettingsProvider';
import { useDateFormatter } from './useDateFormatter';
import { useT } from './LocaleProvider';
import { useVirtualizer } from '@tanstack/react-virtual';
import jsPDF from 'jspdf';
import autoTable from 'jspdf-autotable';
import { printHtml } from '../../native/print';

function extractTextValue(value) {
    if (value == null || typeof value === 'boolean') return '';
    if (typeof value === 'string' || typeof value === 'number') return String(value);
    if (Array.isArray(value)) {
        return value.map((item) => extractTextValue(item)).filter(Boolean).join(', ');
    }
    if (React.isValidElement(value)) {
        return extractTextValue(value.props?.children);
    }
    if (typeof value === 'object') {
        if (typeof value.name === 'string') return value.name;
        if (typeof value.title === 'string') return value.title;
        if (typeof value.label === 'string') return value.label;
        if (typeof value.code === 'string') return value.code;
        if (typeof value.id === 'string' || typeof value.id === 'number') return String(value.id);
        return Object.values(value).map((item) => extractTextValue(item)).filter(Boolean).join(', ');
    }
    return String(value);
}

function getExportColumns(columns) {
    return columns.filter((col) => col.exportable !== false && col.key !== 'actions');
}

// Searchable text a column contributes for a row: its rendered cell text plus
// any custom searchValue accessor — covers nested objects (supplier.name),
// formatted dates/currency, and fields not displayed on screen.
function getColumnSearchText(col, row) {
    if (col.key === 'actions' || col.searchable === false) return '';
    const extras = typeof col.searchValue === 'function' ? [col.searchValue(row)] : [];
    let rendered;
    try {
        rendered = typeof col.render === 'function' ? col.render(row) : row[col.key];
    } catch {
        rendered = row[col.key];
    }
    return [extractTextValue(rendered), ...extras].join(' ');
}

function getCellExportValue(col, row) {
    const rawValue = typeof col.exportValue === 'function'
        ? col.exportValue(row)
        : (typeof col.render === 'function' ? col.render(row) : row[col.key]);

    return extractTextValue(rawValue);
}

// Spreadsheet formula injection: a cell starting with = + - @ (after
// whitespace/control chars) executes when the CSV is opened in Excel or
// LibreOffice. Mirror of server-side TableExport::csvSafe — prefix with
// an apostrophe so it stays literal text; pure numerics (-5) pass.
const CSV_FORMULA_RE = /^[\x00-\x20]*[=+\-@]/;
function csvSafe(val) {
    const s = String(val ?? '');
    if (s === '' || !CSV_FORMULA_RE.test(s) || !Number.isNaN(Number(s))) {
        return s;
    }
    return `'${s}`;
}

function exportToCSV(columns, data, filename = 'export.csv') {
    const exportColumns = getExportColumns(columns);
    const headers = exportColumns.map((c) => `"${c.label}"`).join(',');
    const rows = data.map((row) =>
        exportColumns.map((col) => {
            const val = csvSafe(getCellExportValue(col, row));
            return `"${val.replace(/"/g, '""')}"`;
        }).join(',')
    );
    const csv = [headers, ...rows].join('\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    triggerDownload(blob, filename);
}

function exportToJSON(data, filename = 'export.json') {
    const json = JSON.stringify(data, null, 2);
    const blob = new Blob([json], { type: 'application/json' });
    triggerDownload(blob, filename);
}

function exportToPrint(columns, data, title = 'Exported Data') {
    const exportColumns = getExportColumns(columns);
    const headers = exportColumns.map((c) => `<th style="text-align:left;padding:8px;border-bottom:2px solid #ddd;font-size:13px;">${c.label}</th>`).join('');
    const rows = data.map((row) =>
        `<tr>${exportColumns.map((col) => {
            const val = getCellExportValue(col, row);
            return `<td style="padding:8px;border-bottom:1px solid #eee;font-size:13px;">${val ?? ''}</td>`;
        }).join('')}</tr>`
    ).join('');
    const html = `
        <html><head><title>${title}</title></head><body>
        <h2 style="font-family:sans-serif;">${title}</h2>
        <table style="border-collapse:collapse;width:100%;font-family:sans-serif;">
            <thead><tr>${headers}</tr></thead>
            <tbody>${rows}</tbody>
        </table>
        </body></html>
    `;
    const win = window.open('', '_blank');
    if (!win) {
        // Android WebView can't open popups — print via the native bridge.
        printHtml(html, title);
        return;
    }
    win.document.write(html);
    win.document.close();
    win.focus();
    win.print();
}

function exportToPDF(columns, data, filename = 'export', title = 'Exported Data') {
    const exportColumns = getExportColumns(columns);
    const head = [exportColumns.map((c) => c.label)];
    const body = data.map((row) =>
        exportColumns.map((col) => {
            const val = getCellExportValue(col, row);
            return val ?? '';
        })
    );

    const doc = new jsPDF({ orientation: 'landscape', unit: 'pt', format: 'a4' });
    doc.setFontSize(14);
    doc.text(title, 40, 30);
    autoTable(doc, {
        head,
        body,
        startY: 45,
        styles: { fontSize: 8, cellPadding: 4 },
        headStyles: { fillColor: [79, 70, 229], textColor: 255, fontStyle: 'bold' },
        alternateRowStyles: { fillColor: [245, 247, 250] },
        margin: { left: 40, right: 40 },
    });
    doc.save(`${filename}.pdf`);
}

function triggerDownload(blob, filename) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    a.click();
    URL.revokeObjectURL(url);
}

function resolveActionList(actions, row) {
    const actionList = typeof actions === 'function' ? actions(row) : actions;

    return (Array.isArray(actionList) ? actionList : [])
        .filter(Boolean)
        .filter((action) => {
            if (action.show === undefined) return true;
            return typeof action.show === 'function' ? action.show(row) : !!action.show;
        });
}

function isActionDisabled(action, row) {
    return typeof action.disabled === 'function' ? action.disabled(row) : !!action.disabled;
}

function getActionItemClasses(action, disabled) {
    if (disabled) {
        return 'text-slate-300 dark:text-slate-600 cursor-not-allowed';
    }

    if (action.danger || action.variant === 'danger') {
        return 'text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-900/20';
    }

    if (action.variant === 'success') {
        return 'text-green-600 dark:text-green-400 hover:bg-green-50 dark:hover:bg-green-900/20';
    }

    if (action.variant === 'info') {
        return 'text-blue-600 dark:text-blue-400 hover:bg-blue-50 dark:hover:bg-blue-900/20';
    }

    if (action.variant === 'warning') {
        return 'text-amber-600 dark:text-amber-400 hover:bg-amber-50 dark:hover:bg-amber-900/20';
    }

    if (action.variant === 'teal') {
        return 'text-teal-600 dark:text-teal-400 hover:bg-teal-50 dark:hover:bg-teal-900/20';
    }

    if (action.variant === 'indigo') {
        return 'text-indigo-600 dark:text-indigo-400 hover:bg-indigo-50 dark:hover:bg-indigo-900/20';
    }

    if (action.variant === 'purple') {
        return 'text-purple-600 dark:text-purple-400 hover:bg-purple-50 dark:hover:bg-purple-900/20';
    }

    return 'text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800';
}

function DataTableActionMenu({ actions = [], row, buttonLabel = 'Actions', align = 'right' }) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const [dropUp, setDropUp] = useState(false);
    const menuRef = useRef(null);
    const visibleActions = useMemo(() => resolveActionList(actions, row), [actions, row]);

    // The table body scrolls inside .datatable-scroll, which clips the menu.
    // Flip it upward when there isn't room between the trigger and the
    // scroll container's bottom edge (or the viewport, whichever is tighter).
    const toggleOpen = () => {
        setOpen((prev) => {
            const next = !prev;
            if (next && menuRef.current) {
                const rect = menuRef.current.getBoundingClientRect();
                const estimatedMenuHeight = visibleActions.length * 41 + 16;
                const clip = menuRef.current.closest('.datatable-scroll')?.getBoundingClientRect();
                const boundBottom = Math.min(clip?.bottom ?? Infinity, window.innerHeight);
                const boundTop = Math.max(clip?.top ?? 0, 0);
                setDropUp(rect.bottom + estimatedMenuHeight > boundBottom && rect.top - estimatedMenuHeight > boundTop);
            }
            return next;
        });
    };

    useEffect(() => {
        if (!open) return undefined;

        const handlePointerDown = (event) => {
            if (menuRef.current && !menuRef.current.contains(event.target)) {
                setOpen(false);
            }
        };

        const handleEscape = (event) => {
            if (event.key === 'Escape') {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', handlePointerDown);
        document.addEventListener('keydown', handleEscape);

        return () => {
            document.removeEventListener('mousedown', handlePointerDown);
            document.removeEventListener('keydown', handleEscape);
        };
    }, [open]);

    if (visibleActions.length === 0) {
        return <span className="text-xs text-slate-400 dark:text-slate-500">—</span>;
    }

    return (
        <div ref={menuRef} className="relative inline-flex">
            <button
                type="button"
                onClick={toggleOpen}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-slate-700 dark:text-slate-200 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-800 transition"
            >
                <span>{t(buttonLabel)}</span>
                <ChevronDown className={`w-3.5 h-3.5 transition-transform ${open ? 'rotate-180' : ''}`} />
            </button>

            {open && (
                <div className={`absolute ${align === 'left' ? 'start-0' : 'end-0'} ${dropUp ? 'bottom-full mb-2' : 'top-full mt-2'} min-w-[11rem] bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl shadow-lg z-30 overflow-hidden`}>
                    {visibleActions.map((action, index) => {
                        const Icon = action.icon;
                        const disabled = isActionDisabled(action, row);
                        const itemClassName = `w-full flex items-center gap-2 px-3 py-2.5 text-sm transition ${getActionItemClasses(action, disabled)}`;
                        const label = typeof action.label === 'function' ? action.label(row) : action.label;

                        if (action.href && !disabled) {
                            return (
                                <a
                                    key={`${label || 'action'}-${index}`}
                                    href={typeof action.href === 'function' ? action.href(row) : action.href}
                                    target={action.target}
                                    rel={action.rel}
                                    onClick={() => setOpen(false)}
                                    className={itemClassName}
                                >
                                    {Icon && <Icon className="w-4 h-4" />}
                                    <span>{typeof label === 'string' ? t(label) : label}</span>
                                </a>
                            );
                        }

                        return (
                            <button
                                key={`${label || 'action'}-${index}`}
                                type="button"
                                disabled={disabled}
                                onClick={() => {
                                    if (disabled) return;
                                    setOpen(false);
                                    action.onClick?.(row);
                                }}
                                className={itemClassName}
                            >
                                {Icon && <Icon className="w-4 h-4" />}
                                <span>{typeof label === 'string' ? t(label) : label}</span>
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

const exportIconBtnClass = 'inline-flex items-center justify-center p-2 text-sm text-gray-600 dark:text-slate-300 bg-white dark:bg-slate-900 border border-gray-300 dark:border-slate-700 rounded-lg hover:bg-gray-50 dark:hover:bg-slate-800 transition';

const DataTable = forwardRef(function DataTable({
    columns = [],
    data = [],
    loading = false,
    searchable = true,
    searchPlaceholder = null,
    exportable = true,
    exportFilename = 'export',
    permissions = [],
    pageSize: pageSizeProp = null,
    emptyMessage = 'No records found.',
    title,
    actions,
    rowActions = [],
    filters = [],
    filterValues = {},
    onFilterChange,
    showAddedOn = true,
    totals,
    rowClassName,
    card = true,
    // Yellow accent strip across the top edge of the table card.
    accentStrip = true,
    // Max height of the scrollable table body — rows scroll inside the table
    // instead of growing the whole page. Pass null/false to disable.
    maxBodyHeight = '65vh',
    searchValue,
    onSearchChange,
    columnVisibility = true,
    onRowClick,
    // Server-side mode: the `data` prop is already the current page — the
    // endpoint owns pagination, filtering, search, sorting and export.
    serverSide = false,
    serverPage = 1,
    serverTotal = 0,
    onPageChange,
    onPageSizeChange,
    onSortChange,
    sortKey: sortKeyProp,
    sortDir: sortDirProp,
    onExport,
    totalsData = null,
    // Row grouping — groupBy(row) returns the group key; rows must arrive
    // already ordered by that key (server mode orders by it in the query).
    // A header row is injected before each contiguous group.
    groupBy = null,
    renderGroupHeader = null,
    // Mobile presentation: 'cards' renders each row as a card below `md`,
    // 'table' keeps the scrollable table at every width.
    mobileView = 'cards',
}, ref) {
    const { defaultPagination, loading: settingsLoading, currencySymbol } = useCompanySettings();
    const { formatDateTime, formatDate, formatDateWithDay } = useDateFormatter();
    const t = useT();
    const resolvedPageSize = pageSizeProp === 'All' ? 'All' : (Number(pageSizeProp ?? defaultPagination ?? 10) || 10);

    const isDateColumn = useCallback(
        (col) => col.format === 'date' || (!col.format && /(^date$|_date$)/.test(col.key)),
        []
    );
    const isDateTimeColumn = useCallback(
        (col) => col.format === 'datetime' || (!col.format && /(_at$|_time$|datetime$|date_time$)/.test(col.key)),
        []
    );

    const applyDefaultCellFormatting = useCallback((col) => {
        if (col.render || col.key === 'actions') return col;

        if (isDateTimeColumn(col)) {
            return {
                ...col,
                render: (row) => {
                    const value = row[col.key];
                    const formatted = formatDateTime(value);
                    return formatted || (value ?? <span className="text-gray-400 dark:text-slate-500">—</span>);
                },
                exportValue: (row) => formatDateTime(row[col.key]) || '',
            };
        }

        if (isDateColumn(col)) {
            return {
                ...col,
                render: (row) => {
                    const value = row[col.key];
                    const formatted = col.withWeekday ? formatDateWithDay(value) : formatDate(value);
                    return formatted || (value ?? <span className="text-gray-400 dark:text-slate-500">—</span>);
                },
                exportValue: (row) => (col.withWeekday ? formatDateWithDay(row[col.key]) : formatDate(row[col.key])) || '',
            };
        }

        return col;
    }, [formatDate, formatDateTime, formatDateWithDay, isDateColumn, isDateTimeColumn]);

    const [internalSearch, setInternalSearch] = useState('');
    const search = searchValue !== undefined ? searchValue : internalSearch;
    const handleSearchChange = onSearchChange || setInternalSearch;
    const [internalPage, setCurrentPage] = useState(1);
    const currentPage = serverSide ? serverPage : internalPage;
    const handlePageChange = onPageChange || setCurrentPage;
    const [pageSize, setPageSize] = useState(resolvedPageSize);
    const handlePageSizeChange = (newSize) => {
        if (serverSide) {
            onPageSizeChange?.(newSize);
            return;
        }
        setPageSize(newSize);
        setCurrentPage(1);
    };
    const [internalSortKey, setSortKey] = useState(null);
    const [internalSortDir, setSortDir] = useState('asc');
    const sortKey = serverSide ? (sortKeyProp ?? null) : internalSortKey;
    const sortDir = serverSide ? (sortDirProp ?? 'asc') : internalSortDir;
    const [showColumnsMenu, setShowColumnsMenu] = useState(false);
    const columnsBtnRef = useRef(null);
    const [columnsMenuPos, setColumnsMenuPos] = useState(null);

    // Fixed, viewport-clamped dropdown: the panel is right-aligned under the
    // Columns button but can never extend past either screen edge.
    const toggleColumnsMenu = () => {
        if (!showColumnsMenu && columnsBtnRef.current) {
            const rect = columnsBtnRef.current.getBoundingClientRect();
            const w = Math.min(224, window.innerWidth - 16);
            const left = Math.max(8, Math.min(rect.right - w, window.innerWidth - w - 8));
            const top = Math.min(rect.bottom + 4, window.innerHeight - 220);
            setColumnsMenuPos({ top, left, width: w });
        }
        setShowColumnsMenu((v) => !v);
    };

    // The company default_pagination may be a value outside the preset list
    // (e.g. 20) — always include the active size so the dropdown shows the
    // real selection instead of silently displaying the first option.
    const pageSizeOptions = useMemo(() => {
        const base = serverSide ? [5, 10, 15, 25, 50, 100, 500, 1000, 'All'] : [5, 10, 15, 25, 50, 100, 500, 1000, 'All'];
        const n = Number(pageSize);
        if (!Number.isFinite(n) || base.includes(n)) return base;
        const merged = [...base.filter((o) => o !== 'All'), n].sort((a, b) => a - b);
        return base.includes('All') ? [...merged, 'All'] : merged;
    }, [serverSide, pageSize]);

    // Collapsible filter section key — open/closed persisted per table
    const filtersStorageKey = `datatable-filters:${exportFilename || title || 'table'}`;

    // Column visibility — hidden column keys, persisted per table
    const visibilityStorageKey = `datatable-cols:${exportFilename || title || 'table'}`;
    const [hiddenCols, setHiddenCols] = useState(() => {
        try {
            const saved = localStorage.getItem(visibilityStorageKey);
            const parsed = saved ? JSON.parse(saved) : [];
            return Array.isArray(parsed) ? parsed : [];
        } catch {
            return [];
        }
    });
    useEffect(() => {
        try { localStorage.setItem(visibilityStorageKey, JSON.stringify(hiddenCols)); } catch { /* ignore */ }
    }, [hiddenCols, visibilityStorageKey]);

    // Sync page size when the default setting or prop changes
    useEffect(() => {
        setPageSize(pageSizeProp === 'All' ? 'All' : (Number(pageSizeProp ?? defaultPagination ?? 10) || 10));
    }, [pageSizeProp, defaultPagination]);

    const allColumns = useMemo(() => {
        const result = columns.map(applyDefaultCellFormatting);

        if (!showAddedOn) return result;

        const hasAddedOn = result.some((c) => c.key === 'created_at' || c.label === 'Added On');
        const hasAddedBy = result.some((c) => c.key === 'creator' || c.label === 'Added By');

        if (!hasAddedOn) {
            const addedOnColumn = {
                key: 'created_at',
                label: t('Added On'),
                sortable: true,
                className: 'text-end whitespace-nowrap',
                render: (row) => {
                    const val = row.created_at;
                    if (!val) return <span className="text-gray-400">—</span>;
                    return <span className="text-xs text-gray-500 dark:text-slate-400">{formatDateTime(val)}</span>;
                },
                exportValue: (row) => row.created_at ? formatDateTime(row.created_at) : '',
            };
            const actionsIdx = result.findIndex((c) => c.key === 'actions');
            if (actionsIdx >= 0) {
                result.splice(actionsIdx, 0, addedOnColumn);
            } else {
                result.push(addedOnColumn);
            }
        }

        if (!hasAddedBy) {
            const addedByColumn = {
                key: 'creator',
                label: t('Added By'),
                sortable: false,
                render: (row) => (
                    <span className="text-xs text-gray-500 dark:text-slate-400">{row.creator?.name || '—'}</span>
                ),
                exportValue: (row) => row.creator?.name || '',
            };
            const actionsIdx = result.findIndex((c) => c.key === 'actions');
            if (actionsIdx >= 0) {
                result.splice(actionsIdx, 0, addedByColumn);
            } else {
                result.push(addedByColumn);
            }
        }

        return result;
    }, [columns, showAddedOn, formatDateTime, formatDate, formatDateWithDay]);

    // Columns offered in the visibility dropdown (actions column is always pinned)
    const hideableColumns = useMemo(
        () => allColumns.filter((c) => c.key !== 'actions' && c.hideable !== false),
        [allColumns]
    );

    // Columns actually rendered/exported — hidden keys that no longer exist are ignored
    const visibleColumns = useMemo(() => {
        const visible = allColumns.filter((c) => c.key === 'actions' || c.hideable === false || !hiddenCols.includes(c.key));
        return visible.length > 0 ? visible : allColumns;
    }, [allColumns, hiddenCols]);

    const activeHiddenCount = useMemo(
        () => hiddenCols.filter((k) => hideableColumns.some((c) => c.key === k)).length,
        [hiddenCols, hideableColumns]
    );

    const toggleColumn = useCallback((key) => {
        setHiddenCols((prev) => {
            if (prev.includes(key)) return prev.filter((k) => k !== key);
            // Always keep at least one column visible
            const stillVisible = allColumns.filter((c) => c.key !== 'actions' && c.hideable !== false && !prev.includes(c.key));
            if (stillVisible.length <= 1) return prev;
            return [...prev, key];
        });
    }, [allColumns]);

    // Auto-generated search placeholder naming only the table's "live" search
    // columns — those that actually produce text with letters (names, codes,
    // references, statuses) in the current data. Numeric-only columns like
    // amounts, dates, and quantities are excluded.
    const autoSearchPlaceholder = useMemo(() => {
        const isLiveSearchColumn = (col) => {
            if (col.key === 'actions' || col.searchable === false) return false;
            if (typeof col.label !== 'string' || !col.label.trim()) return false;
            return data.some((row) => {
                let text = getColumnSearchText(col, row);
                if (currencySymbol) text = text.split(String(currencySymbol)).join('');
                return /[a-z]/i.test(text.replace(/[\d\s.,:%()\-_/]/g, ''));
            });
        };
        const labels = allColumns
            .filter(isLiveSearchColumn)
            .map((col) => t(col.label.trim()))
            .slice(0, 4);
        return labels.length ? t('Search {cols}...', { cols: labels.join(', ') }) : t('Search...');
    }, [allColumns, data, currencySymbol, t]);

    // Precompute searchable text per row so every displayed field is searchable.
    // Server mode: rows arrive pre-searched — skip the per-row extraction.
    const searchTexts = useMemo(() => {
        const map = new Map();
        if (serverSide) return map;
        data.forEach((row) => {
            map.set(row, allColumns.map((col) => getColumnSearchText(col, row)).join(' ').toLowerCase());
        });
        return map;
    }, [data, allColumns, serverSide]);

    const filteredData = useMemo(() => {
        let result = data;

        // Server mode: rows arrive pre-filtered/pre-searched
        if (serverSide) return result;

        // Apply column filters
        if (filters.length > 0) {
            filters.forEach((filter) => {
                const val = filterValues[filter.key];
                if (val === undefined || val === null || val === '' || (Array.isArray(val) && val.length === 0)) return;
                // 'all' is the system-wide union convention for branch filters
                // (an explicit allValue works for any other filter) — either
                // way it filters nothing client-side.
                const unionValue = filter.allValue || (filter.key === 'branch_id' ? 'all' : null);
                if (unionValue && String(val) === String(unionValue)) return;

                result = result.filter((row) => {
                    const rowVal = filter.accessor
                        ? filter.accessor(row)
                        : row[filter.key];
                    if (filter.multiple) {
                        return Array.isArray(val) && val.includes(String(rowVal));
                    }
                    // Array-valued rows (e.g. payment_methods) match when
                    // any element equals the selected filter value.
                    if (Array.isArray(rowVal)) {
                        return rowVal.map(String).includes(String(val));
                    }
                    return String(rowVal) === String(val);
                });
            });
        }

        // Apply search
        if (search) {
            const lower = search.toLowerCase();
            result = result.filter((row) => (searchTexts.get(row) || '').includes(lower));
        }

        return result;
    }, [data, search, searchTexts, filters, filterValues, serverSide]);

    const sortedData = useMemo(() => {
        if (serverSide || !sortKey) return filteredData;
        return [...filteredData].sort((a, b) => {
            const aVal = a[sortKey];
            const bVal = b[sortKey];
            if (aVal == null) return 1;
            if (bVal == null) return -1;
            if (typeof aVal === 'number' && typeof bVal === 'number') {
                return sortDir === 'asc' ? aVal - bVal : bVal - aVal;
            }
            return sortDir === 'asc'
                ? String(aVal).localeCompare(String(bVal))
                : String(bVal).localeCompare(String(aVal));
        });
    }, [filteredData, sortKey, sortDir, serverSide]);

    const effectivePageSize = pageSize === 'All' ? Infinity : Number(pageSize);
    const totalItems = serverSide ? serverTotal : sortedData.length;
    const totalPages = serverSide
        ? (effectivePageSize === Infinity ? 1 : Math.ceil(serverTotal / effectivePageSize))
        : (effectivePageSize === Infinity ? 1 : Math.ceil(sortedData.length / effectivePageSize));
    const currentData = serverSide
        ? sortedData
        : sortedData.slice((currentPage - 1) * (effectivePageSize === Infinity ? sortedData.length : effectivePageSize), currentPage * (effectivePageSize === Infinity ? sortedData.length : effectivePageSize));

    // Optional row grouping — groupBy(row) supplies the group key and rows
    // are expected to arrive already ordered by it (server mode orders by it
    // in the query). A header sentinel is injected before each contiguous
    // group so one flat list feeds both the plain and virtualized paths.
    const rowItems = useMemo(() => {
        if (typeof groupBy !== 'function') return currentData;
        const items = [];
        let lastKey;
        let hasKey = false;
        currentData.forEach((row) => {
            const key = groupBy(row);
            if (!hasKey || key !== lastKey) {
                items.push({ __groupHeader: true, groupKey: key, groupRows: [] });
                lastKey = key;
                hasKey = true;
            }
            items[items.length - 1].groupRows.push(row);
            items.push(row);
        });
        return items;
    }, [currentData, groupBy]);

    // Row virtualization: when the scrollable body holds more rows than the
    // threshold (e.g. "All" on a large dataset), render only the visible
    // slice plus overscan, with spacer rows preserving total scroll height.
    // Requires maxBodyHeight — without a bounded scroll container there is
    // nothing to virtualize against.
    const scrollRef = useRef(null);
    const virtualize = !!maxBodyHeight && rowItems.length > 100;
    const rowVirtualizer = useVirtualizer({
        count: virtualize ? rowItems.length : 0,
        getScrollElement: () => scrollRef.current,
        estimateSize: () => 46,
        overscan: 10,
        getItemKey: (i) => {
            const item = rowItems[i];
            return item?.__groupHeader ? `group-${i}` : (item?.id ?? i);
        },
    });
    const virtualItems = virtualize ? rowVirtualizer.getVirtualItems() : [];
    const colSpan = visibleColumns.length + (rowActions.length > 0 ? 1 : 0);

    // Re-measure when the row set or column set changes (page switches,
    // column toggles) — stale cached heights would misalign the spacers.
    useEffect(() => {
        if (virtualize) rowVirtualizer.measure();
    }, [virtualize, rowVirtualizer, rowItems, visibleColumns]);

    const handleSort = (key) => {
        if (serverSide) {
            onSortChange?.(key, sortKey === key && sortDir === 'asc' ? 'desc' : 'asc');
            return;
        }
        if (sortKey === key) {
            setSortDir(sortDir === 'asc' ? 'desc' : 'asc');
        } else {
            setSortKey(key);
            setSortDir('asc');
        }
    };

    const exportColumns = visibleColumns.map((c) => (typeof c.label === 'string' ? { ...c, label: t(c.label) } : c));
    const exportTitle = typeof title === 'string' ? t(title) : t('Exported Data');

    const handleExport = (type) => {
        if (serverSide && onExport) {
            onExport(type);
            return;
        }
        if (type === 'csv') exportToCSV(exportColumns, sortedData, `${exportFilename}.csv`);
        else if (type === 'json') exportToJSON(sortedData, `${exportFilename}.json`);
        else if (type === 'pdf') exportToPDF(exportColumns, sortedData, exportFilename, exportTitle);
        else if (type === 'print') exportToPrint(exportColumns, sortedData, exportTitle);
    };

    useImperativeHandle(ref, () => ({
        exportCSV: () => exportToCSV(exportColumns, sortedData, `${exportFilename}.csv`),
        exportPDF: () => exportToPDF(exportColumns, sortedData, exportFilename, exportTitle),
        exportJSON: () => exportToJSON(sortedData, `${exportFilename}.json`),
        exportPrint: () => exportToPrint(exportColumns, sortedData, exportTitle),
    }), [exportColumns, sortedData, exportFilename]);

    return (
        <div className={card ? "bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 relative" : "relative"}>
            {card && accentStrip && (
                <div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl" />
            )}
            {(title || searchable || exportable || actions || filters.length > 0 || (columnVisibility && hideableColumns.length > 1)) && (
                <div className="p-3 sm:p-4 border-b border-gray-100 dark:border-slate-800 space-y-2 sm:space-y-3">
                {filters.length > 0 && (
                    <FilterDropdown
                        variant="section"
                        filters={filters}
                        values={filterValues}
                        onChange={onFilterChange}
                        onClear={() => onFilterChange?.({})}
                        storageKey={filtersStorageKey}
                    />
                )}
                <div className="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-2 sm:gap-4">
                    <div className="flex items-center gap-2 sm:gap-3 flex-1 w-full sm:w-auto">
                        {title && <h3 className="text-base font-semibold text-gray-800 dark:text-white whitespace-nowrap">{typeof title === 'string' ? t(title) : title}</h3>}
                        {searchable && (
                            <div className="relative flex-1 max-w-none sm:max-w-xs">
                                <Search className="absolute start-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 dark:text-slate-500" />
                                <input
                                    type="text"
                                    value={search}
                                    onChange={(e) => { handleSearchChange(e.target.value); setCurrentPage(1); }}
                                    placeholder={searchPlaceholder ? t(searchPlaceholder) : autoSearchPlaceholder}
                                    className="w-full ps-9 pe-3 py-2 text-sm border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-900 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                                />
                            </div>
                        )}
                    </div>
                    <div className="flex items-center gap-2 flex-wrap">
                        {actions}
                        {columnVisibility && hideableColumns.length > 1 && (
                            <div className="relative">
                                <button
                                    ref={columnsBtnRef}
                                    onClick={toggleColumnsMenu}
                                    className="inline-flex items-center gap-1.5 sm:gap-2 px-2.5 py-1.5 text-xs sm:px-3 sm:py-2 sm:text-sm text-gray-600 dark:text-slate-300 bg-white dark:bg-slate-900 border border-gray-300 dark:border-slate-700 rounded-lg hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                                >
                                    <Columns3 className="w-4 h-4" />
                                    {t('Columns')}
                                    {activeHiddenCount > 0 && (
                                        <span className="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 text-[10px] font-bold text-white bg-indigo-600 rounded-full">
                                            {activeHiddenCount}
                                        </span>
                                    )}
                                </button>
                                {showColumnsMenu && (
                                    <>
                                        <div className="fixed inset-0 z-10" onClick={() => setShowColumnsMenu(false)} />
                                        <div style={columnsMenuPos || undefined} className="fixed bg-white dark:bg-slate-900 rounded-lg shadow-xl border border-gray-200 dark:border-slate-800 z-20 py-1">
                                            <div className="flex items-center justify-between px-4 py-2 border-b border-gray-100 dark:border-slate-800">
                                                <span className="text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase tracking-wide">{t('Toggle columns')}</span>
                                                {activeHiddenCount > 0 && (
                                                    <button
                                                        onClick={() => setHiddenCols([])}
                                                        className="inline-flex items-center gap-1 text-xs text-indigo-600 dark:text-indigo-400 hover:text-indigo-700 dark:hover:text-indigo-300 transition"
                                                    >
                                                        <RotateCcw className="w-3 h-3" />
                                                        {t('Reset')}
                                                    </button>
                                                )}
                                            </div>
                                            <div className="max-h-72 overflow-y-auto">
                                                {hideableColumns.map((col) => {
                                                    const isVisible = !hiddenCols.includes(col.key);
                                                    const isLastVisible = isVisible && hideableColumns.filter((c) => !hiddenCols.includes(c.key)).length <= 1;
                                                    return (
                                                        <button
                                                            key={col.key}
                                                            onClick={() => !isLastVisible && toggleColumn(col.key)}
                                                            disabled={isLastVisible}
                                                            className={`w-full flex items-center gap-2.5 px-3 sm:px-4 py-1.5 sm:py-2 text-xs sm:text-sm transition ${
                                                                isLastVisible
                                                                    ? 'text-slate-400 dark:text-slate-500 cursor-not-allowed'
                                                                    : 'text-gray-600 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800'
                                                            }`}
                                                        >
                                                            <span className={`w-4 h-4 flex items-center justify-center rounded border flex-shrink-0 ${
                                                                isVisible
                                                                    ? 'bg-indigo-600 border-indigo-600 text-white'
                                                                    : 'border-gray-300 dark:border-slate-600'
                                                            }`}>
                                                                {isVisible && <Check className="w-3 h-3" />}
                                                            </span>
                                                            <span className="truncate">{typeof col.label === 'string' ? t(col.label) : col.label}</span>
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    </>
                                )}
                            </div>
                        )}
                        {exportable && (permissions.includes('export.view')) && (
                            <div className="flex items-center gap-1">
                                <button type="button" onClick={() => handleExport('pdf')} title={t('Export PDF')} className={exportIconBtnClass}>
                                    <FileDown className="w-4 h-4 text-red-600 dark:text-red-400" />
                                </button>
                                <button type="button" onClick={() => handleExport('csv')} title={t('Export CSV')} className={exportIconBtnClass}>
                                    <FileSpreadsheet className="w-4 h-4 text-green-600 dark:text-green-400" />
                                </button>
                                <button type="button" onClick={() => handleExport('json')} title={t('Export JSON')} className={exportIconBtnClass}>
                                    <FileText className="w-4 h-4 text-blue-600 dark:text-blue-400" />
                                </button>
                                <button type="button" onClick={() => handleExport('print')} title={t('Print')} className={exportIconBtnClass}>
                                    <Printer className="w-4 h-4 text-gray-500 dark:text-slate-400" />
                                </button>
                            </div>
                        )}
                    </div>
                </div>
                </div>
            )}

            <div ref={scrollRef} className={`datatable-scroll overflow-auto ${mobileView === 'cards' ? 'hidden md:block' : ''}`} style={maxBodyHeight ? { maxHeight: maxBodyHeight } : undefined}>
                <table className="w-full">
                    <thead>
                        <tr className="bg-gray-50 dark:bg-slate-800 border-b border-gray-200 dark:border-slate-700">
                            {visibleColumns.map((col) => (
                                <th
                                    key={col.key}
                                    onClick={() => col.sortable !== false && handleSort(col.key)}
                                    className={`sticky top-0 z-10 bg-gray-50 dark:bg-slate-800 shadow-[inset_0_-1px_0_0_#e5e7eb] dark:shadow-[inset_0_-1px_0_0_#334155] px-4 py-3 text-start text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase tracking-wider ${col.sortable !== false ? 'cursor-pointer select-none hover:text-gray-700 dark:hover:text-slate-200' : ''} ${col.className || ''}`}
                                >
                                    <div className="inline-flex items-center gap-1">
                                        {typeof col.label === 'string' ? t(col.label) : col.label}
                                        {col.sortable !== false && sortKey === col.key && (
                                            sortDir === 'asc' ? <ArrowUp className="w-3 h-3" /> : <ArrowDown className="w-3 h-3" />
                                        )}
                                        {col.sortable !== false && sortKey !== col.key && (
                                            <ArrowUpDown className="w-3 h-3 opacity-30" />
                                        )}
                                    </div>
                                </th>
                            ))}
                            {rowActions.length > 0 && (
                                <th className="sticky top-0 z-10 bg-gray-50 dark:bg-slate-800 shadow-[inset_0_-1px_0_0_#e5e7eb] dark:shadow-[inset_0_-1px_0_0_#334155] px-4 py-3 text-end text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase tracking-wider">
                                    {t('Actions')}
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-gray-100 dark:divide-slate-800">
                        {loading ? (
                            Array.from({ length: 5 }).map((_, i) => (
                                <tr key={`skeleton-${i}`}>
                                    {visibleColumns.map((col) => (
                                        <td key={col.key} className="px-4 py-3">
                                            <div className="h-4 bg-gray-100 dark:bg-slate-800 rounded animate-pulse" style={{ width: `${60 + Math.random() * 40}%` }} />
                                        </td>
                                    ))}
                                </tr>
                            ))
                        ) : currentData.length === 0 ? (
                            <tr>
                                <td colSpan={visibleColumns.length + (rowActions.length > 0 ? 1 : 0)} className="px-4 py-12 text-center text-gray-400 dark:text-slate-500">
                                    {t(emptyMessage)}
                                </td>
                            </tr>
                        ) : (
                            (() => {
                                const renderGroupHeaderRow = (item, i, virtualItem) => (
                                    <tr
                                        key={`group-${i}`}
                                        ref={virtualItem ? rowVirtualizer.measureElement : undefined}
                                        data-index={virtualItem ? virtualItem.index : undefined}
                                        className="bg-indigo-50/70 dark:bg-slate-800/80"
                                    >
                                        <td colSpan={colSpan} className="px-4 py-2 text-xs font-bold uppercase tracking-wider text-indigo-700 dark:text-indigo-300">
                                            {renderGroupHeader ? renderGroupHeader(item.groupKey, item.groupRows) : String(item.groupKey)}
                                        </td>
                                    </tr>
                                );

                                const renderRow = (row, i, virtualItem) => (
                                    <tr
                                        key={row.id || i}
                                        ref={virtualItem ? rowVirtualizer.measureElement : undefined}
                                        data-index={virtualItem ? virtualItem.index : undefined}
                                        onClick={onRowClick ? (e) => {
                                            if (e.target.closest('button, a, input, select, textarea, label, [data-no-row-click]')) return;
                                            onRowClick(row);
                                        } : undefined}
                                        className={`hover:bg-gray-50 dark:hover:bg-slate-800/50 transition ${onRowClick ? 'cursor-pointer' : ''} ${typeof rowClassName === 'function' ? rowClassName(row) : ''}`}
                                    >
                                        {visibleColumns.map((col) => (
                                            <td key={col.key} className={`px-4 py-3 text-sm text-gray-700 dark:text-slate-300 ${col.className || ''}`}>
                                                {col.render ? col.render(row) : (
                                                    // Objects crash React — guard so one bad cell
                                                    // can't white-screen the whole table.
                                                    row[col.key] != null && typeof row[col.key] === 'object'
                                                        ? ''
                                                        : row[col.key]
                                                )}
                                            </td>
                                        ))}
                                        {rowActions.length > 0 && (
                                            <td className="px-4 py-3 text-end">
                                                <div className="flex items-center justify-end">
                                                    <DataTableActionMenu actions={rowActions} row={row} />
                                                </div>
                                            </td>
                                        )}
                                    </tr>
                                );

                                const renderItem = (item, i, virtualItem) =>
                                    item?.__groupHeader ? renderGroupHeaderRow(item, i, virtualItem) : renderRow(item, i, virtualItem);

                                if (!virtualize) {
                                    return rowItems.map((item, i) => renderItem(item, i, null));
                                }

                                const topPad = virtualItems.length > 0 ? virtualItems[0].start : 0;
                                const bottomPad = virtualItems.length > 0
                                    ? rowVirtualizer.getTotalSize() - virtualItems[virtualItems.length - 1].end
                                    : 0;

                                return (
                                    <>
                                        {topPad > 0 && (
                                            <tr aria-hidden="true"><td colSpan={colSpan} style={{ height: topPad, padding: 0, border: 0 }} /></tr>
                                        )}
                                        {virtualItems.map((vi) => renderItem(rowItems[vi.index], vi.index, vi))}
                                        {bottomPad > 0 && (
                                            <tr aria-hidden="true"><td colSpan={colSpan} style={{ height: bottomPad, padding: 0, border: 0 }} /></tr>
                                        )}
                                    </>
                                );
                            })()
                        )}
                    </tbody>
                    {totals && !loading && currentData.length > 0 && (
                        <tfoot>
                            <tr className="bg-gray-50 dark:bg-slate-800 border-t-2 border-gray-200 dark:border-slate-700 font-bold text-base">
                                {visibleColumns.map((col) => (
                                    <td key={col.key} className={`sticky bottom-0 z-10 bg-gray-50 dark:bg-slate-800 shadow-[inset_0_2px_0_0_#e5e7eb] dark:shadow-[inset_0_2px_0_0_#334155] px-4 py-3 text-gray-800 dark:text-slate-100 ${col.className || ''}`}>
                                        {totals[col.key] ? totals[col.key](totalsData || sortedData) : ''}
                                    </td>
                                ))}
                                {rowActions.length > 0 && <td className="sticky bottom-0 z-10 bg-gray-50 dark:bg-slate-800 shadow-[inset_0_2px_0_0_#e5e7eb] dark:shadow-[inset_0_2px_0_0_#334155] px-4 py-3" />}
                            </tr>
                        </tfoot>
                    )}
                </table>
            </div>

            {mobileView === 'cards' && (
                <div className="md:hidden divide-y divide-gray-100 dark:divide-slate-800">
                    {loading ? (
                        Array.from({ length: 3 }).map((_, i) => (
                            <div key={`card-skeleton-${i}`} className="px-3 py-3 space-y-1.5">
                                <div className="h-3.5 w-1/2 bg-gray-100 dark:bg-slate-800 rounded animate-pulse" />
                                <div className="h-2.5 w-3/4 bg-gray-100 dark:bg-slate-800 rounded animate-pulse" />
                                <div className="h-2.5 w-2/3 bg-gray-100 dark:bg-slate-800 rounded animate-pulse" />
                            </div>
                        ))
                    ) : currentData.length === 0 ? (
                        <div className="px-4 py-12 text-center text-gray-400 dark:text-slate-500">
                            {t(emptyMessage)}
                        </div>
                    ) : (
                        rowItems.map((item, i) => {
                            if (item?.__groupHeader) {
                                return (
                                    <div key={`group-${i}`} className="px-3 py-2 bg-indigo-50/70 dark:bg-slate-800/80 text-[11px] font-bold uppercase tracking-wider text-indigo-700 dark:text-indigo-300">
                                        {renderGroupHeader ? renderGroupHeader(item.groupKey, item.groupRows) : String(item.groupKey)}
                                    </div>
                                );
                            }
                            const row = item;
                            const mobileCols = visibleColumns.filter((c) => !(c.mobileHidden || c.hideOnMobile) && c.key !== 'actions');
                            const titleCol = mobileCols.find((c) => c.cardTitle || c.isTitle) || mobileCols[0];
                            const fieldCols = mobileCols.filter((c) => c !== titleCol).slice(0, 4);
                            const cell = (col) => (col.render ? col.render(row) : (
                                row[col.key] != null && typeof row[col.key] === 'object' ? '' : row[col.key]
                            ));
                            return (
                                <div
                                    key={row.id || i}
                                    onClick={onRowClick ? (e) => {
                                        if (e.target.closest('button, a, input, select, textarea, label, [data-no-row-click]')) return;
                                        onRowClick(row);
                                    } : undefined}
                                    className={`px-3 py-2.5 ${onRowClick ? 'cursor-pointer active:bg-gray-50 dark:active:bg-slate-800/50' : ''} ${typeof rowClassName === 'function' ? rowClassName(row) : ''}`}
                                >
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="min-w-0 flex-1 text-[13px] font-semibold text-gray-900 dark:text-slate-100 truncate">
                                            {titleCol ? cell(titleCol) : ''}
                                        </div>
                                        {rowActions.length > 0 && (
                                            <div className="-my-1 -me-1 flex-shrink-0">
                                                <DataTableActionMenu actions={rowActions} row={row} />
                                            </div>
                                        )}
                                    </div>
                                    {fieldCols.length > 0 && (
                                        <dl className="mt-1 space-y-0.5">
                                            {fieldCols.map((col) => (
                                                <div key={col.key} className="flex items-baseline justify-between gap-2">
                                                    <dt className="flex-shrink-0 pt-0.5 text-[9px] font-medium uppercase tracking-wide text-gray-500 dark:text-slate-400">
                                                        {typeof col.label === 'string' ? t(col.label) : col.label}
                                                    </dt>
                                                    <dd className="min-w-0 text-end text-[11px] text-gray-700 dark:text-slate-300">
                                                        {cell(col)}
                                                    </dd>
                                                </div>
                                            ))}
                                        </dl>
                                    )}
                                </div>
                            );
                        })
                    )}
                </div>
            )}

            {totalPages >= 1 && (
                <Pagination
                    currentPage={currentPage}
                    onPageChange={handlePageChange}
                    pageSize={pageSize}
                    onPageSizeChange={handlePageSizeChange}
                    totalItems={totalItems}
                    pageSizeOptions={pageSizeOptions}
                    showPageSize={!loading && !settingsLoading}
                />
            )}
        </div>
    );
});

DataTable.ActionMenu = DataTableActionMenu;

export default DataTable;
