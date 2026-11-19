import React, { useState } from 'react';
import { Menu, X } from 'lucide-react';

const LINKS = [
    { href: '#home', label: 'Home' },
    { href: '#about', label: 'About' },
    { href: '#features', label: 'Features' },
    { href: '#get-started', label: 'How it works' },
    { href: '#pricing', label: 'Pricing' },
    { href: '#contact', label: 'Contact' },
];

export default function LandingNav({ onLogin, onRegister }) {
    const [open, setOpen] = useState(false);

    return (
        <header className="sticky top-0 z-50 bg-white/90 backdrop-blur border-b border-slate-100">
            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 lg:h-20 flex items-center justify-between">
                <a href="#home" className="flex items-center gap-2.5">
                    <img src="app-logo.png" alt="Sehacore" className="w-9 h-9 rounded-xl" />
                    <span className="text-xl font-bold text-slate-900 tracking-tight">Sehacore</span>
                </a>

                <nav className="hidden lg:flex items-center gap-8 text-sm font-medium text-slate-600">
                    {LINKS.map((l) => (
                        <a key={l.href} href={l.href} className="hover:text-[#0795ad] transition-colors">
                            {l.label}
                        </a>
                    ))}
                </nav>

                <div className="hidden lg:flex items-center gap-5">
                    <button onClick={onLogin} className="text-sm font-semibold text-slate-700 hover:text-[#0795ad] transition-colors">
                        Login
                    </button>
                    <button
                        onClick={onRegister}
                        className="text-sm font-semibold text-white px-6 py-2.5 rounded-full shadow-lg hover:opacity-90 transition"
                        style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}
                    >
                        Start Free
                    </button>
                </div>

                <button
                    className="lg:hidden w-10 h-10 flex items-center justify-center text-slate-700"
                    onClick={() => setOpen((v) => !v)}
                    aria-label="Toggle menu"
                >
                    {open ? <X size={22} /> : <Menu size={22} />}
                </button>
            </div>

            {open && (
                <div className="lg:hidden border-t border-slate-100 bg-white px-4 py-4 space-y-1">
                    {LINKS.map((l) => (
                        <a
                            key={l.href}
                            href={l.href}
                            onClick={() => setOpen(false)}
                            className="block px-3 py-2.5 rounded-lg text-sm font-medium text-slate-700 hover:bg-slate-50"
                        >
                            {l.label}
                        </a>
                    ))}
                    <div className="flex gap-3 pt-3 px-3">
                        <button
                            onClick={() => { setOpen(false); onLogin(); }}
                            className="flex-1 text-sm font-semibold text-slate-700 border border-slate-200 rounded-full py-2.5"
                        >
                            Login
                        </button>
                        <button
                            onClick={() => { setOpen(false); onRegister(); }}
                            className="flex-1 text-sm font-semibold text-white rounded-full py-2.5"
                            style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}
                        >
                            Start Free
                        </button>
                    </div>
                </div>
            )}
        </header>
    );
}
