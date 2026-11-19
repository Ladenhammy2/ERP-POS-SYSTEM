import React, { useState } from 'react';
import axios from 'axios';
import { Mail, Phone, Send, CheckCircle2, AlertCircle } from 'lucide-react';

const inputCls =
    'w-full bg-[#f4f1fb] border border-transparent rounded-xl px-4 py-3 text-sm text-slate-700 placeholder-slate-400 outline-none focus:bg-white focus:border-[#14b8cf]/50 focus:ring-2 focus:ring-[#14b8cf]/20 transition';

export default function Contact({ contact }) {
    const [form, setForm] = useState({ name: '', email: '', phone: '', subject: '', message: '', website: '' });
    const [state, setState] = useState({ sending: false, sent: false, error: '' });

    const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }));

    const submit = async (e) => {
        e.preventDefault();
        setState({ sending: true, sent: false, error: '' });
        try {
            const res = await axios.post('superadmin/api/contact', form);
            setState({ sending: false, sent: true, error: res.data?.message || '' });
            setForm({ name: '', email: '', phone: '', subject: '', message: '', website: '' });
        } catch (err) {
            const data = err.response?.data;
            const firstField = data?.errors ? Object.values(data.errors)[0]?.[0] : null;
            setState({
                sending: false,
                sent: false,
                error: firstField || data?.message || 'Could not send your message — please try again.',
            });
        }
    };

    return (
        <section id="contact" className="relative py-20 lg:py-28 overflow-hidden">
            <div className="pointer-events-none absolute -top-24 -left-40 w-[30rem] h-[30rem] rounded-full bg-[#eef3ff] blur-3xl opacity-70" />
            <div className="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 grid lg:grid-cols-2 gap-14">
                <div className="reveal">
                    <span className="text-[13px] font-semibold tracking-wide text-[#00b4a0] uppercase">
                        Contact us
                    </span>
                    <h2 className="mt-4 text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight leading-tight">
                        Talk to a human about your shop
                    </h2>
                    <p className="mt-5 text-slate-500 leading-relaxed max-w-md">
                        Questions about plans, onboarding or migrating your existing data?
                        Send a message — we reply fast.
                    </p>
                    <ul className="mt-9 space-y-5">
                        {contact?.support_email && (
                            <li className="flex items-center gap-4">
                                <span className="w-11 h-11 rounded-2xl bg-[#e6faf7] text-[#00b4a0] flex items-center justify-center shrink-0">
                                    <Mail size={19} />
                                </span>
                                <div>
                                    <p className="text-xs text-slate-400 font-medium">Email us</p>
                                    <a href={`mailto:${contact.support_email}`} className="font-semibold text-slate-800 hover:text-[#0795ad]">
                                        {contact.support_email}
                                    </a>
                                </div>
                            </li>
                        )}
                        {contact?.support_phone && (
                            <li className="flex items-center gap-4">
                                <span className="w-11 h-11 rounded-2xl bg-[#eef0ff] text-[#6a5cff] flex items-center justify-center shrink-0">
                                    <Phone size={19} />
                                </span>
                                <div>
                                    <p className="text-xs text-slate-400 font-medium">Call us</p>
                                    <a href={`tel:${contact.support_phone}`} className="font-semibold text-slate-800 hover:text-[#0795ad]">
                                        {contact.support_phone}
                                    </a>
                                </div>
                            </li>
                        )}
                    </ul>
                </div>

                <div className="reveal" style={{ '--reveal-delay': '120ms' }}>
                    <form onSubmit={submit} className="bg-white rounded-3xl border border-slate-100 shadow-xl p-7 sm:p-9">
                        <p className="font-bold text-slate-900 text-lg">Please fill up the form</p>

                        {state.sent && (
                            <div className="mt-5 flex items-start gap-2.5 bg-emerald-50 border border-emerald-200 text-emerald-700 rounded-xl px-4 py-3 text-sm">
                                <CheckCircle2 size={17} className="mt-0.5 shrink-0" />
                                {state.error || 'Message sent — we will get back to you shortly.'}
                            </div>
                        )}
                        {state.error && !state.sent && (
                            <div className="mt-5 flex items-start gap-2.5 bg-rose-50 border border-rose-200 text-rose-700 rounded-xl px-4 py-3 text-sm">
                                <AlertCircle size={17} className="mt-0.5 shrink-0" />
                                {state.error}
                            </div>
                        )}

                        {/* Honeypot — invisible to humans; bots that fill it get a fake success server-side */}
                        <input
                            type="text"
                            name="website"
                            value={form.website}
                            onChange={set('website')}
                            tabIndex={-1}
                            autoComplete="off"
                            aria-hidden="true"
                            className="absolute -left-[9999px] top-0 h-0 w-0 opacity-0"
                        />

                        <div className="mt-6 grid sm:grid-cols-2 gap-4">
                            <input type="text" required maxLength={100} placeholder="Your name" className={inputCls} value={form.name} onChange={set('name')} />
                            <input type="email" required maxLength={190} placeholder="Email address" className={inputCls} value={form.email} onChange={set('email')} />
                        </div>
                        <div className="mt-4 grid sm:grid-cols-2 gap-4">
                            <input type="tel" maxLength={30} placeholder="Phone (optional)" className={inputCls} value={form.phone} onChange={set('phone')} />
                            <input type="text" maxLength={150} placeholder="Subject (optional)" className={inputCls} value={form.subject} onChange={set('subject')} />
                        </div>
                        <textarea
                            required
                            maxLength={3000}
                            rows={5}
                            placeholder="Your message"
                            className={`${inputCls} mt-4 resize-none`}
                            value={form.message}
                            onChange={set('message')}
                        />
                        <button
                            type="submit"
                            disabled={state.sending}
                            className="mt-6 inline-flex items-center gap-2 text-white font-semibold px-8 py-3 rounded-full shadow-lg hover:opacity-90 transition disabled:opacity-50"
                            style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}
                        >
                            <Send size={16} />
                            {state.sending ? 'Sending…' : 'Send Message'}
                        </button>
                    </form>
                </div>
            </div>
        </section>
    );
}
