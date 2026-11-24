import React, { useState, useEffect, useRef, useCallback } from 'react';
import { Document, Page, pdfjs } from 'react-pdf';
import {
    ZoomIn,
    ZoomOut,
    RotateCw,
    ChevronLeft,
    ChevronRight,
    Maximize,
    Download,
    FileText,
} from 'lucide-react';
import { useT } from '../../../../components/shared';
// Set up pdf.js worker
pdfjs.GlobalWorkerOptions.workerSrc = `//unpkg.com/pdfjs-dist@${pdfjs.version}/build/pdf.worker.min.mjs`;

export default function DocumentViewer({ version, streamUrl, className = '' }) {
    const [numPages, setNumPages] = useState(null);
    const [pageNumber, setPageNumber] = useState(1);
    const [scale, setScale] = useState(1.0);
    const [rotation, setRotation] = useState(0);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const containerRef = useRef(null);
    const t = useT();

    const isPdf = version?.mime_type === 'application/pdf';
    const isImage = version?.is_image || ['image/jpeg', 'image/png', 'image/gif', 'image/webp'].includes(version?.mime_type);

    useEffect(() => {
        setLoading(true);
        setError(null);
        setPageNumber(1);
        setScale(1.0);
        setRotation(0);
    }, [version?.id, streamUrl]);

    const onDocumentLoadSuccess = useCallback((pdf) => {
        setNumPages(pdf.numPages);
        setLoading(false);
        setError(null);
    }, []);

    const onDocumentLoadError = useCallback((err) => {
        console.error('PDF load error:', err);
        setError(t('Failed to load PDF'));
        setLoading(false);
    }, []);

    const zoomIn = () => setScale((s) => Math.min(s + 0.25, 3.0));
    const zoomOut = () => setScale((s) => Math.max(s - 0.25, 0.5));
    const rotate = () => setRotation((r) => (r + 90) % 360);
    const prevPage = () => setPageNumber((p) => Math.max(1, p - 1));
    const nextPage = () => setPageNumber((p) => Math.min(numPages || 1, p + 1));

    const fullscreen = () => {
        if (containerRef.current) {
            if (document.fullscreenElement) {
                document.exitFullscreen();
            } else {
                containerRef.current.requestFullscreen?.();
            }
        }
    };

    if (!version) {
        return (
            <div className={`flex items-center justify-center bg-gray-50 dark:bg-slate-800 rounded-lg ${className}`} style={{ minHeight: '400px' }}>
                <p className="text-gray-400 dark:text-slate-500 text-sm">{t('No document to display')}</p>
            </div>
        );
    }

    return (
        <div ref={containerRef} className={`flex flex-col bg-gray-50 dark:bg-slate-800 rounded-lg overflow-hidden ${className}`}>
            {/* Toolbar */}
            <div className="flex items-center justify-between px-3 py-2 bg-white dark:bg-slate-900 border-b border-gray-200 dark:border-slate-700 flex-wrap gap-2">
                <div className="flex items-center gap-1">
                    {isPdf && (
                        <>
                            <button onClick={prevPage} disabled={pageNumber <= 1} className="p-1.5 rounded hover:bg-gray-100 dark:hover:bg-slate-700 disabled:opacity-30">
                                <ChevronLeft className="w-4 h-4 text-gray-600 dark:text-slate-300" />
                            </button>
                            <span className="text-xs text-gray-600 dark:text-slate-300 px-2">
                                {pageNumber} / {numPages || '?'}
                            </span>
                            <button onClick={nextPage} disabled={!!numPages && pageNumber >= numPages} className="p-1.5 rounded hover:bg-gray-100 dark:hover:bg-slate-700 disabled:opacity-30">
                                <ChevronRight className="w-4 h-4 text-gray-600 dark:text-slate-300" />
                            </button>
                        </>
                    )}
                    <span className="text-xs text-gray-400 dark:text-slate-500 ml-2 truncate max-w-[200px]">{version.original_filename}</span>
                </div>
                <div className="flex items-center gap-1">
                    <button onClick={zoomOut} className="p-1.5 rounded hover:bg-gray-100 dark:hover:bg-slate-700" title={t('Zoom out')}>
                        <ZoomOut className="w-4 h-4 text-gray-600 dark:text-slate-300" />
                    </button>
                    <span className="text-xs text-gray-600 dark:text-slate-300 px-1">{Math.round(scale * 100)}%</span>
                    <button onClick={zoomIn} className="p-1.5 rounded hover:bg-gray-100 dark:hover:bg-slate-700" title={t('Zoom in')}>
                        <ZoomIn className="w-4 h-4 text-gray-600 dark:text-slate-300" />
                    </button>
                    <button onClick={rotate} className="p-1.5 rounded hover:bg-gray-100 dark:hover:bg-slate-700" title={t('Rotate')}>
                        <RotateCw className="w-4 h-4 text-gray-600 dark:text-slate-300" />
                    </button>
                    <button onClick={fullscreen} className="p-1.5 rounded hover:bg-gray-100 dark:hover:bg-slate-700" title={t('Fullscreen')}>
                        <Maximize className="w-4 h-4 text-gray-600 dark:text-slate-300" />
                    </button>
                    <a href={streamUrl} download={version.original_filename} className="p-1.5 rounded hover:bg-gray-100 dark:hover:bg-slate-700" title={t('Download')}>
                        <Download className="w-4 h-4 text-gray-600 dark:text-slate-300" />
                    </a>
                </div>
            </div>

            {/* Content */}
            <div className="flex-1 overflow-auto flex items-start justify-center p-4" style={{ minHeight: '400px' }}>
                {loading && (
                    <div className="flex flex-col items-center justify-center py-20">
                        <div className="w-8 h-8 border-2 border-indigo-500 border-t-transparent rounded-full animate-spin mb-2" />
                        <p className="text-sm text-gray-400 dark:text-slate-500">{t('Loading document...')}</p>
                    </div>
                )}
                {error && (
                    <div className="flex flex-col items-center justify-center py-20">
                        <FileText className="w-12 h-12 text-gray-300 dark:text-slate-600 mb-2" />
                        <p className="text-sm text-red-500">{error}</p>
                    </div>
                )}
                {isPdf && (
                    <Document
                        file={streamUrl}
                        onLoadSuccess={onDocumentLoadSuccess}
                        onLoadError={onDocumentLoadError}
                        loading={null}
                        error={null}
                        className={loading || error ? 'hidden' : ''}
                    >
                        <Page
                            pageNumber={pageNumber}
                            scale={scale}
                            rotate={rotation}
                            className="shadow-lg"
                            loading={null}
                        />
                    </Document>
                )}
                {isImage && (
                    <img
                        src={streamUrl}
                        alt={version.original_filename}
                        style={{ transform: `scale(${scale}) rotate(${rotation}deg)`, transformOrigin: 'center', transition: 'transform 0.2s' }}
                        className="max-w-full shadow-lg"
                        onLoad={() => setLoading(false)}
                        onError={() => { setError(t('Failed to load image')); setLoading(false); }}
                    />
                )}
                {!isPdf && !isImage && (
                    <div className="flex flex-col items-center justify-center py-20">
                        <FileText className="w-12 h-12 text-gray-300 dark:text-slate-600 mb-3" />
                        <p className="text-sm text-gray-500 dark:text-slate-400 mb-3">{t('Preview not available for this file type.')}</p>
                        <a href={streamUrl} download={version.original_filename} className="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">
                            <Download className="w-4 h-4" />
                            {t('Download to view')}
                        </a>
                    </div>
                )}
            </div>
        </div>
    );
}
