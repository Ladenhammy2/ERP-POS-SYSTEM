import React from 'react';
import { Download } from 'lucide-react';

export default function LandingFooter({ onLogin, onRegister }) {
    return (
        <footer className="bg-slate-900 text-slate-400">
            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-16 grid sm:grid-cols-2 lg:grid-cols-4 gap-10">
                <div>
                    <div className="flex items-center gap-2.5">
                        <img src="app-logo.png" alt="Sehacore" className="w-9 h-9 rounded-xl" />
                        <span className="text-xl font-bold text-white tracking-tight">Sehacore</span>
                    </div>
                    <p className="mt-5 text-sm leading-relaxed">
                        All-in-one point of sale and business management — sell online or offline,
                        across every branch you own.
                    </p>
                </div>

                <div>
                    <p className="text-sm font-bold text-white uppercase tracking-wide">Product</p>
                    <ul className="mt-5 space-y-3 text-sm">
                        <li><a href="#features" className="hover:text-white transition-colors">Features</a></li>
                        <li><a href="#pricing" className="hover:text-white transition-colors">Pricing</a></li>
                        <li><a href="#about" className="hover:text-white transition-colors">About</a></li>
                        <li><a href="#contact" className="hover:text-white transition-colors">Contact</a></li>
                    </ul>
                </div>

                <div>
                    <p className="text-sm font-bold text-white uppercase tracking-wide">Get started</p>
                    <ul className="mt-5 space-y-3 text-sm">
                        <li><button onClick={onRegister} className="hover:text-white transition-colors">Start free trial</button></li>
                        <li><button onClick={onLogin} className="hover:text-white transition-colors">Sign in</button></li>
                        <li>
                            <a href="downloads/sehacore.apk" className="inline-flex items-center gap-1.5 hover:text-white transition-colors">
                                <Download size={14} /> Android app
                            </a>
                        </li>
                    </ul>
                </div>

                <div>
                    <p className="text-sm font-bold text-white uppercase tracking-wide">Highlights</p>
                    <ul className="mt-5 space-y-3 text-sm">
                        <li>Offline-capable POS</li>
                        <li>Batch &amp; expiry tracking</li>
                        <li>Multi-branch inventory</li>
                        <li>24+ live reports</li>
                    </ul>
                </div>
            </div>
            <div className="border-t border-slate-800">
                <p className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 text-center text-xs text-slate-500">
                    © {new Date().getFullYear()} Sehacore. All rights reserved.
                </p>
            </div>
        </footer>
    );
}
