import React, { useRef, useEffect, useState, useCallback } from 'react';
import { Eraser } from 'lucide-react';
import { useT } from './LocaleProvider';

/**
 * Canvas-based signature pad.
 *
 * Props:
 *   value      — existing signature (base64 data URL) to display
 *   onChange   — called with base64 data URL when a signature is drawn, or '' when cleared
 *   label      — label text above the pad
 *   height     — canvas height in px (default 180)
 *   className  — extra classes
 */
export default function SignaturePad({ value, onChange, label = 'E-Signature', height = 180, className = '' }) {
    const t = useT();
    const canvasRef = useRef(null);
    const [isDrawing, setIsDrawing] = useState(false);
    const [hasDrawn, setHasDrawn] = useState(false);
    const lastPoint = useRef(null);

    // Set up canvas context with high-DPI scaling
    const setupCanvas = useCallback(() => {
        const canvas = canvasRef.current;
        if (!canvas) return;
        const ctx = canvas.getContext('2d');
        const ratio = window.devicePixelRatio || 1;
        const rect = canvas.getBoundingClientRect();
        canvas.width = rect.width * ratio;
        canvas.height = height * ratio;
        ctx.scale(ratio, ratio);
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';
        ctx.lineWidth = 2;
        ctx.strokeStyle = '#1e293b';
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, rect.width, height);
    }, [height]);

    // Initialize canvas on mount
    useEffect(() => {
        setupCanvas();
        // If there's an existing signature, draw it
        if (value) {
            const canvas = canvasRef.current;
            const ctx = canvas.getContext('2d');
            const img = new Image();
            img.onload = () => {
                const rect = canvas.getBoundingClientRect();
                ctx.drawImage(img, 0, 0, rect.width, height);
                setHasDrawn(true);
            };
            img.src = value;
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Handle window resize
    useEffect(() => {
        const handleResize = () => {
            // Save current signature
            const canvas = canvasRef.current;
            if (!canvas) return;
            const dataUrl = canvas.toDataURL('image/png');
            setupCanvas();
            if (hasDrawn || value) {
                const img = new Image();
                img.onload = () => {
                    const rect = canvas.getBoundingClientRect();
                    ctx.drawImage(img, 0, 0, rect.width, height);
                };
                img.src = dataUrl;
            }
        };
        window.addEventListener('resize', handleResize);
        return () => window.removeEventListener('resize', handleResize);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [hasDrawn, value]);

    const getPos = (e) => {
        const canvas = canvasRef.current;
        const rect = canvas.getBoundingClientRect();
        const clientX = e.touches ? e.touches[0].clientX : e.clientX;
        const clientY = e.touches ? e.touches[0].clientY : e.clientY;
        return {
            x: clientX - rect.left,
            y: clientY - rect.top,
        };
    };

    const startDrawing = (e) => {
        e.preventDefault();
        const pos = getPos(e);
        lastPoint.current = pos;
        setIsDrawing(true);
    };

    const draw = (e) => {
        if (!isDrawing) return;
        e.preventDefault();
        const canvas = canvasRef.current;
        const ctx = canvas.getContext('2d');
        const pos = getPos(e);
        ctx.beginPath();
        ctx.moveTo(lastPoint.current.x, lastPoint.current.y);
        ctx.lineTo(pos.x, pos.y);
        ctx.stroke();
        lastPoint.current = pos;
        if (!hasDrawn) setHasDrawn(true);
    };

    const stopDrawing = (e) => {
        if (!isDrawing) return;
        e?.preventDefault();
        setIsDrawing(false);
        lastPoint.current = null;
        // Emit the signature data URL
        const canvas = canvasRef.current;
        if (canvas && onChange) {
            onChange(canvas.toDataURL('image/png'));
        }
    };

    const clear = () => {
        const canvas = canvasRef.current;
        const ctx = canvas.getContext('2d');
        const rect = canvas.getBoundingClientRect();
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, rect.width, height);
        setHasDrawn(false);
        if (onChange) onChange('');
    };

    return (
        <div className={className}>
            {label && (
                <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t(label)}</label>
            )}
            <div className="relative rounded-lg border border-gray-300 dark:border-slate-700 overflow-hidden bg-white">
                <canvas
                    ref={canvasRef}
                    style={{ width: '100%', height: `${height}px`, touchAction: 'none' }}
                    className="cursor-crosshair"
                    onMouseDown={startDrawing}
                    onMouseMove={draw}
                    onMouseUp={stopDrawing}
                    onMouseLeave={stopDrawing}
                    onTouchStart={startDrawing}
                    onTouchMove={draw}
                    onTouchEnd={stopDrawing}
                />
                {!hasDrawn && !value && (
                    <div className="absolute inset-0 flex items-center justify-center pointer-events-none">
                        <span className="text-gray-300 dark:text-slate-600 text-sm select-none">{t('Sign here...')}</span>
                    </div>
                )}
            </div>
            <div className="flex items-center justify-between mt-2">
                <p className="text-xs text-gray-400 dark:text-slate-500">
                    {hasDrawn || value ? t('Signature captured') : t('Draw your signature above')}
                </p>
                {(hasDrawn || value) && (
                    <button
                        type="button"
                        onClick={clear}
                        className="inline-flex items-center gap-1 text-xs text-red-600 hover:text-red-700 dark:text-red-400 font-medium"
                    >
                        <Eraser className="w-3.5 h-3.5" />
                        {t('Clear')}
                    </button>
                )}
            </div>
        </div>
    );
}
