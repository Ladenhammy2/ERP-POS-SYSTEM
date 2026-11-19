import React from 'react';

const STATS = [
    { value: '24+', label: 'Built-in reports' },
    { value: '9+', label: 'Modules in one platform' },
    { value: '100%', label: 'Offline-capable POS' },
    { value: '1', label: 'Login for every branch' },
];

export default function StatsBand() {
    return (
        <section
            className="reveal py-14 lg:py-16"
            style={{ background: 'linear-gradient(120deg, #0795ad 0%, #00b4a0 100%)' }}
        >
            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 grid grid-cols-2 lg:grid-cols-4 gap-8">
                {STATS.map((s) => (
                    <div key={s.label} className="text-center">
                        <p className="text-3xl sm:text-4xl font-extrabold text-white">{s.value}</p>
                        <p className="mt-2 text-sm font-medium text-white/75">{s.label}</p>
                    </div>
                ))}
            </div>
        </section>
    );
}
