import React, { useState, useRef, useMemo } from 'react';
import axios from 'axios';
import { useToast, Button, DataTable, useT } from '../../../components/shared';
import { Upload, Download, FileSpreadsheet, FileText, AlertCircle, CheckCircle2, XCircle, Loader2, Info } from 'lucide-react';

export default function ImportProductPage({ permissions = [] }) {
    const [file, setFile] = useState(null);
    const [skipErrors, setSkipErrors] = useState(true);
    const [hasHeader, setHasHeader] = useState(true);
    const [busy, setBusy] = useState(false);
    const [mode, setMode] = useState('idle'); // idle | preview | imported
    const [summary, setSummary] = useState(null);
    const toast = useToast();
    const t = useT();
    const fileInputRef = useRef(null);

    const reset = () => {
        setFile(null);
        setSummary(null);
        setMode('idle');
        if (fileInputRef.current) fileInputRef.current.value = '';
    };

    const handleFileChange = (e) => {
        const selected = e.target.files?.[0] || null;
        setFile(selected);
        setSummary(null);
        setMode('idle');
    };

    const handleTemplateDownload = () => {
        window.open('api/products/import-template', '_blank');
    };

    const buildFormData = () => {
        const data = new FormData();
        data.append('file', file);
        data.append('skip_errors', skipErrors ? '1' : '0');
        data.append('has_header', hasHeader ? '1' : '0');
        return data;
    };

    const handlePreview = async () => {
        if (!file) {
            toast.error(t('Please select a file first.'));
            return;
        }
        setBusy(true);
        setMode('idle');
        setSummary(null);
        try {
            const res = await axios.post('api/products/import-preview', buildFormData(), {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            setSummary(res.data.summary);
            setMode('preview');
            if (res.data.summary?.failed > 0 && res.data.summary?.created === 0) {
                toast.warning(t('Preview found validation issues. Review the errors below.'));
            } else {
                toast.success(t('Preview completed. Review the rows before importing.'));
            }
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to preview file.'));
        } finally {
            setBusy(false);
        }
    };

    const handleImport = async () => {
        if (!file) {
            toast.error(t('Please select a file first.'));
            return;
        }
        setBusy(true);
        try {
            const res = await axios.post('api/products/import', buildFormData(), {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            setSummary(res.data.summary);
            setMode('imported');
            if (res.data.summary?.created > 0) {
                toast.success(res.data.message || t('Imported {count} product(s).', { count: res.data.summary.created }));
            } else {
                toast.warning(res.data.message || t('No products were created.'));
            }
        } catch (err) {
            const data = err.response?.data;
            if (data?.summary) {
                setSummary(data.summary);
                setMode('imported');
            }
            toast.error(data?.message || t('Failed to import products.'));
        } finally {
            setBusy(false);
        }
    };

    const errorColumns = useMemo(() => [
        { key: 'row', label: t('Row'), sortable: true },
        { key: 'sku', label: t('SKU'), sortable: true, render: (r) => r.sku || '—' },
        { key: 'message', label: t('Error') },
    ], []);

    const createdColumns = useMemo(() => [
        { key: 'sku', label: t('SKU'), sortable: true },
        { key: 'name', label: t('Product Name'), sortable: true },
    ], []);

    const stats = useMemo(() => {
        if (!summary) return null;
        return [
            { label: t('Total Rows'), value: summary.total_rows ?? 0, icon: FileSpreadsheet, cls: 'text-slate-600 dark:text-slate-300', bg: 'bg-slate-100 dark:bg-slate-800' },
            { label: t('Created'), value: summary.created ?? 0, icon: CheckCircle2, cls: 'text-green-600 dark:text-green-400', bg: 'bg-green-100 dark:bg-green-900/30' },
            { label: t('Skipped'), value: summary.skipped ?? 0, icon: Info, cls: 'text-blue-600 dark:text-blue-400', bg: 'bg-blue-100 dark:bg-blue-900/30' },
            { label: t('Failed'), value: summary.failed ?? 0, icon: XCircle, cls: 'text-red-600 dark:text-red-400', bg: 'bg-red-100 dark:bg-red-900/30' },
        ];
    }, [summary]);

    return (
        <div className="space-y-6">
            {/* Header */}
            <div className="flex items-start justify-between gap-4 flex-wrap">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Import Products')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">
                        {t('Bulk import product master data via Excel or CSV. This creates new products only.')}
                    </p>
                </div>
                <Button onClick={handleTemplateDownload} variant="secondary">
                    <Download className="w-4 h-4 mr-1.5" />
                    {t('Download Template')}
                </Button>
            </div>

            {/* Instructions */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                <div className="flex items-start gap-3">
                    <Info className="w-5 h-5 text-indigo-500 mt-0.5 shrink-0" />
                    <div className="text-sm text-slate-600 dark:text-slate-300 space-y-2">
                        <p className="font-medium text-slate-800 dark:text-slate-200">{t('How to import')}</p>
                        <ol className="list-decimal list-inside space-y-1 text-xs">
                            <li>{t('Download the template and fill in your product rows.')}</li>
                            <li>{t('Use the exact column headers from the template.')}</li>
                            <li>{t('Lookup columns (category, brand, unit, supplier, warranty_policy) must match existing names in the current company.')}</li>
                            <li>{t('Booleans accept: yes/no, true/false, 1/0.')}</li>
                            <li>{t('Leave SKU blank to auto-generate one.')}</li>
                            <li>{t('Opening stock and variants are not imported here.')}</li>
                        </ol>
                    </div>
                </div>
            </div>

            {/* Upload */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6 space-y-4">
                <div>
                    <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">{t('Upload File')}</label>
                    <div
                        className="border-2 border-dashed border-slate-300 dark:border-slate-700 rounded-xl p-8 text-center cursor-pointer hover:border-indigo-400 dark:hover:border-indigo-500 transition-colors"
                        onClick={() => fileInputRef.current?.click()}
                        onDragOver={(e) => e.preventDefault()}
                        onDrop={(e) => {
                            e.preventDefault();
                            const dropped = e.dataTransfer.files?.[0];
                            if (dropped) {
                                setFile(dropped);
                                setSummary(null);
                                setMode('idle');
                            }
                        }}
                    >
                        <input
                            ref={fileInputRef}
                            type="file"
                            accept=".xlsx,.xls,.csv"
                            onChange={handleFileChange}
                            className="hidden"
                        />
                        {file ? (
                            <div className="flex flex-col items-center gap-2">
                                <FileSpreadsheet className="w-8 h-8 text-indigo-500" />
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{file.name}</span>
                                <span className="text-xs text-slate-400">{t('{size} KB', { size: (file.size / 1024).toFixed(1) })}</span>
                            </div>
                        ) : (
                            <div className="flex flex-col items-center gap-2">
                                <Upload className="w-8 h-8 text-slate-400" />
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Click to browse or drop a file here')}</span>
                                <span className="text-xs text-slate-400">{t('.xlsx, .xls, .csv (max 10MB)')}</span>
                            </div>
                        )}
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-6 pt-2">
                    <label className="inline-flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={skipErrors}
                            onChange={(e) => setSkipErrors(e.target.checked)}
                            className="rounded border-slate-300 dark:border-slate-600 text-indigo-600 focus:ring-indigo-500"
                        />
                        {t('Skip rows with errors')}
                    </label>
                    <label className="inline-flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={hasHeader}
                            onChange={(e) => setHasHeader(e.target.checked)}
                            className="rounded border-slate-300 dark:border-slate-600 text-indigo-600 focus:ring-indigo-500"
                        />
                        {t('File has a header row')}
                    </label>
                </div>

                <div className="flex flex-wrap items-center gap-3 pt-2">
                    <Button onClick={handlePreview} disabled={!file || busy} variant="secondary">
                        {busy && mode !== 'imported' ? <Loader2 className="w-4 h-4 mr-1.5 animate-spin" /> : <FileText className="w-4 h-4 mr-1.5" />}
                        {t('Preview')}
                    </Button>
                    <Button onClick={handleImport} disabled={!file || busy}>
                        {busy ? <Loader2 className="w-4 h-4 mr-1.5 animate-spin" /> : <Upload className="w-4 h-4 mr-1.5" />}
                        {t('Import Products')}
                    </Button>
                    {(file || summary) && (
                        <Button onClick={reset} variant="ghost" disabled={busy}>
                            {t('Reset')}
                        </Button>
                    )}
                </div>
            </div>

            {/* Results */}
            {summary && stats && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6 space-y-5">
                    <div className="flex items-center justify-between">
                        <h3 className="text-base font-semibold text-slate-800 dark:text-slate-100">
                            {mode === 'imported' ? t('Import Results') : t('Preview Results')}
                        </h3>
                        {mode === 'preview' && (
                            <span className="text-xs text-slate-400">{t('Preview does not save products.')}</span>
                        )}
                    </div>

                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                        {stats.map((s) => {
                            const Icon = s.icon;
                            return (
                                <div key={t(s.label)} className={`rounded-lg p-4 ${s.bg}`}>
                                    <div className="flex items-center gap-2">
                                        <Icon className={`w-4 h-4 ${s.cls}`} />
                                        <span className="text-xs font-medium text-slate-500 dark:text-slate-400">{t(s.label)}</span>
                                    </div>
                                    <div className={`mt-2 text-2xl font-bold ${s.cls}`}>{s.value}</div>
                                </div>
                            );
                        })}
                    </div>

                    {summary.created_products?.length > 0 && (
                        <div>
                            <h4 className="text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">{t('Created Products')}</h4>
                            <DataTable
                                columns={createdColumns}
                                data={summary.created_products}
                                pageSize={10}
                                exportable={false}
                                searchable={false}
                            />
                        </div>
                    )}

                    {summary.errors?.length > 0 && (
                        <div>
                            <h4 className="text-sm font-medium text-red-600 dark:text-red-400 mb-2 flex items-center gap-1.5">
                                <AlertCircle className="w-4 h-4" />
                                {t('Errors ({count})', { count: summary.errors.length })}
                            </h4>
                            <DataTable
                                columns={errorColumns}
                                data={summary.errors}
                                pageSize={10}
                                exportable={false}
                                searchable={false}
                            />
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
