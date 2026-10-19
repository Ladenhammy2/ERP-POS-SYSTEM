import React, { useRef, useEffect, useState } from 'react';
import { ChevronDown, ChevronUp } from 'lucide-react';

const baseClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none resize-none transition-all';

const COLLAPSED_ROWS = 2;
const EXPANDED_ROWS = 6;

export default function ExpandableTextarea({ value, onChange, placeholder = '', className = '', disabled = false, collapsedRows = COLLAPSED_ROWS, expandedRows = EXPANDED_ROWS }) {
    const textareaRef = useRef(null);
    const [expanded, setExpanded] = useState(false);

    // Auto-expand on mount if content is long
    useEffect(() => {
        if (value && value.split('\n').length > collapsedRows) {
            setExpanded(true);
        }
    }, []);

    const currentRows = expanded ? expandedRows : collapsedRows;

    return (
        <div className={`relative ${className}`}>
            <textarea
                ref={textareaRef}
                value={value}
                onChange={(e) => onChange?.(e.target.value)}
                placeholder={placeholder}
                rows={currentRows}
                disabled={disabled}
                className={baseClass}
            />
            <button
                type="button"
                onClick={() => setExpanded((prev) => !prev)}
                className="absolute right-2 bottom-2 p-1 text-gray-400 hover:text-indigo-500 dark:hover:text-indigo-400 rounded transition"
                title={expanded ? 'Collapse' : 'Expand for more space'}
            >
                {expanded ? <ChevronUp className="w-4 h-4" /> : <ChevronDown className="w-4 h-4" />}
            </button>
        </div>
    );
}
