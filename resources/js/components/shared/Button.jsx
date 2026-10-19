import React from 'react';

const variants = {
    primary: 'bg-indigo-600 hover:bg-indigo-700 text-white border-transparent',
    secondary: 'bg-white hover:bg-gray-50 text-gray-700 border-gray-300',
    danger: 'bg-red-600 hover:bg-red-700 text-white border-transparent',
    danger_outline: 'bg-transparent hover:bg-red-50 text-red-600 border-red-300',
    success: 'bg-green-600 hover:bg-green-700 text-white border-transparent',
    ghost: 'bg-transparent hover:bg-gray-100 text-gray-600 border-transparent',
    outline: 'bg-transparent hover:bg-indigo-50 text-indigo-600 border-indigo-300',
};

const sizes = {
    sm: 'px-2.5 py-1 text-xs sm:px-3 sm:py-1.5 sm:text-sm gap-1 sm:gap-1.5',
    md: 'px-3 py-1.5 text-xs sm:px-4 sm:py-2 sm:text-sm gap-1.5 sm:gap-2',
    lg: 'px-4 py-2 text-sm sm:px-6 sm:py-3 sm:text-base gap-1.5 sm:gap-2',
    icon: 'p-1.5 sm:p-2',
};

export default function Button({
    children,
    variant = 'primary',
    size = 'md',
    loading = false,
    disabled = false,
    icon: Icon,
    className = '',
    ...props
}) {
    return (
        <button
            disabled={disabled || loading}
            className={`inline-flex items-center justify-center font-medium rounded-lg border transition duration-150 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-1 disabled:opacity-50 disabled:cursor-not-allowed ${variants[variant]} ${sizes[size]} ${className}`}
            {...props}
        >
            {loading ? (
                <svg className="animate-spin w-4 h-4" fill="none" viewBox="0 0 24 24">
                    <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                    <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                </svg>
            ) : (
                Icon && <Icon className="w-4 h-4" />
            )}
            {children}
        </button>
    );
}
