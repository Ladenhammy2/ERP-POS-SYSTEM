import React, { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import {
    Bot, Send, Sparkles, Loader2, ArrowRight, User, ChevronDown,
    Plus, MessageSquare, History, Pencil, Trash2, Check, X,
} from 'lucide-react';
import { useCurrencyFormatter, useDateFormatter, useToast, DeleteConfirmation, useT } from '@shared';

/** Lazily-loaded mermaid renderer for ```mermaid fenced blocks. */
function MermaidDiagram({ code }) {
    const t = useT();
    const [svg, setSvg] = useState(null);
    const [failed, setFailed] = useState(false);
    useEffect(() => {
        let live = true;
        import('mermaid')
            .then(({ default: mermaid }) => {
                mermaid.initialize({ startOnLoad: false, securityLevel: 'strict', theme: 'neutral', fontFamily: 'inherit' });
                return mermaid.render(`mmd-${Math.random().toString(36).slice(2)}`, code);
            })
            .then((res) => { if (live) setSvg(res.svg); })
            .catch(() => { if (live) setFailed(true); });
        return () => { live = false; };
    }, [code]);
    if (failed) {
        return <pre className="mt-2 text-xs bg-slate-50 dark:bg-slate-800 rounded-lg p-3 overflow-x-auto whitespace-pre-wrap">{code}</pre>;
    }
    if (!svg) {
        return <div className="mt-2 flex items-center gap-2 text-xs text-slate-400"><Loader2 className="w-3.5 h-3.5 animate-spin" /> {t('Drawing diagram…')}</div>;
    }
    return <div className="mt-2 overflow-x-auto rounded-lg bg-white dark:bg-slate-800 p-3 [&_svg]:max-w-full" dangerouslySetInnerHTML={{ __html: svg }} />;
}

/** Numbered step-flow — how_to guides rendered as a process diagram. */
function FlowSteps({ flow }) {
    const t = useT();
    const [open, setOpen] = useState(true);
    if (!flow?.steps?.length) return null;
    return (
        <div className="mt-2 rounded-xl border border-indigo-100 dark:border-indigo-500/20 overflow-hidden">
            <button onClick={() => setOpen(!open)} className="w-full flex items-center justify-between px-3 py-2 bg-indigo-50 dark:bg-indigo-500/10 text-xs font-semibold text-indigo-700 dark:text-indigo-300">
                <span>{flow.title || t('Steps')}</span>
                <ChevronDown className={`w-3.5 h-3.5 transition-transform ${open ? 'rotate-180' : ''}`} />
            </button>
            {open && (
                <ol className="p-3 space-y-0">
                    {flow.steps.map((s, i) => (
                        <li key={i} className="relative flex gap-3 pb-3 last:pb-0">
                            {i < flow.steps.length - 1 && (
                                <span className="absolute left-[9px] top-6 bottom-0 w-px bg-indigo-200 dark:bg-indigo-500/30" />
                            )}
                            <span className="w-[19px] h-[19px] rounded-full bg-indigo-600 text-white text-[10px] font-bold flex items-center justify-center flex-shrink-0 mt-0.5 z-10">
                                {i + 1}
                            </span>
                            <span className="text-xs text-slate-600 dark:text-slate-300 leading-relaxed pt-0.5">{s}</span>
                        </li>
                    ))}
                </ol>
            )}
        </div>
    );
}

/** Minimal markdown — fenced blocks (mermaid/code), **bold**, `code`, headings, bullets, numbered lists, tables. */
function renderText(text) {
    const inline = (s, k) =>
        s.split(/(\*\*[^*]+\*\*|`[^`]+`)/g).map((seg, i) => {
            if (seg.startsWith('**') && seg.endsWith('**')) return <strong key={`${k}-${i}`} className="font-semibold">{seg.slice(2, -2)}</strong>;
            if (seg.startsWith('`') && seg.endsWith('`')) return <code key={`${k}-${i}`} className="px-1 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-[0.85em]">{seg.slice(1, -1)}</code>;
            return <React.Fragment key={`${k}-${i}`}>{seg}</React.Fragment>;
        });

    const headingClass = (level) => ({
        1: 'text-base font-bold mt-3 mb-1 text-slate-900 dark:text-white',
        2: 'text-sm font-bold mt-3 mb-1 text-slate-900 dark:text-white',
    }[Math.min(level, 2)] || 'text-sm font-semibold mt-2 mb-0.5 text-slate-800 dark:text-slate-100');

    const parseTable = (rows, key) => {
        // Cells may carry embedded markup the model emits (<br>, <ul><li>) —
        // turn those into separate display lines instead of stripping to a run-on.
        const cells = (row) => row.replace(/^\|/, '').replace(/\|$/, '').split('|').map((c) => c.trim());
        const cellLines = (cell) =>
            cell.replace(/<li\s*>/gi, '• ')
                .split(/<br\s*\/?\s*>|<\/li\s*>|<\/p\s*>|<\/?ul\s*>/i)
                .map((s) => s.replace(/<\/?[^>]+>/g, '').trim())
                .filter(Boolean);
        const isSep = (row) => cells(row).every((c) => /^:?-{2,}:?$/.test(c) || c === '');
        const header = cells(rows[0]);
        const body = rows.slice(1).filter((r) => !isSep(r)).map(cells);
        return (
            <div key={key} className="mt-2 overflow-x-auto rounded-lg border border-slate-200 dark:border-slate-700">
                <table className="min-w-full text-xs">
                    <thead>
                        <tr className="bg-slate-50 dark:bg-slate-800/60 text-slate-500 dark:text-slate-400">
                            {header.map((c, i) => <th key={i} className="px-3 py-2 text-left font-semibold align-top">{cellLines(c).map((l, li) => <div key={li}>{inline(l, `h-${key}-${i}-${li}`)}</div>)}</th>)}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                        {body.map((row, i) => (
                            <tr key={i} className="text-slate-700 dark:text-slate-300 align-top">
                                {row.map((c, j) => <td key={j} className="px-3 py-2 align-top">{cellLines(c).map((l, li) => <div key={li}>{inline(l, `c-${key}-${i}-${j}-${li}`)}</div>)}</td>)}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        );
    };

    // Split off fenced blocks first: ```lang\n…```
    const blocks = String(text || '').split(/```(\w*)\n([\s\S]*?)```/g);
    // blocks: [text, lang, code, text, lang, code, …]
    const out = [];
    for (let b = 0; b < blocks.length; b += 3) {
        const plain = blocks[b];
        const lang = blocks[b + 1];
        const code = blocks[b + 2];

        const lines = plain.split('\n');
        let bullets = [];
        let numbers = [];
        let tableLines = [];
        const flush = () => {
            if (bullets.length) {
                out.push(<ul key={`ul-${out.length}`} className="list-disc pl-5 space-y-1 my-1">{bullets}</ul>);
                bullets = [];
            }
            if (numbers.length) {
                out.push(<ol key={`ol-${out.length}`} className="list-decimal pl-5 space-y-1 my-1">{numbers}</ol>);
                numbers = [];
            }
            if (tableLines.length) {
                if (tableLines.length > 1 && tableLines.some((r) => r.replace(/[\s|:-]/g, '') === '')) {
                    out.push(parseTable(tableLines, `tbl-${out.length}`));
                } else {
                    tableLines.forEach((r, i) => out.push(<p key={`tp-${out.length}-${i}`}>{inline(r, `tp-${out.length}-${i}`)}</p>));
                }
                tableLines = [];
            }
        };
        lines.forEach((line, i) => {
            const t = line.trim();
            if (/^[-•*]\s+/.test(t) && !/^\*\*[^*]+\*\*\s*$/.test(t)) {
                numbers.length || tableLines.length ? flush() : null;
                bullets.push(<li key={`${b}-${i}`}>{inline(t.replace(/^[-•*]\s+/, ''), `${b}-${i}`)}</li>);
            } else if (/^\d{1,3}[.)]\s+/.test(t)) {
                bullets.length || tableLines.length ? flush() : null;
                numbers.push(<li key={`${b}-${i}`}>{inline(t.replace(/^\d{1,3}[.)]\s+/, ''), `${b}-${i}`)}</li>);
            } else if (t.startsWith('|') && t.endsWith('|') && t.length > 1) {
                bullets.length || numbers.length ? flush() : null;
                tableLines.push(t);
            } else {
                flush();
                const h = t.match(/^(#{1,6})\s+(.*)$/);
                if (h) {
                    out.push(<div key={`h-${b}-${i}`} className={headingClass(h[1].length)}>{inline(h[2], `h-${b}-${i}`)}</div>);
                } else if (/^(?:-{3,}|_{3,}|\*{3,})$/.test(t)) {
                    out.push(<hr key={`hr-${b}-${i}`} className="my-3 border-slate-200 dark:border-slate-700" />);
                } else if (t !== '') {
                    out.push(<p key={`p-${b}-${i}`}>{inline(t, `${b}-${i}`)}</p>);
                }
            }
        });
        flush();

        if (lang === 'mermaid' && code) {
            out.push(<MermaidDiagram key={`mmd-${b}`} code={code.trim()} />);
        } else if (code) {
            out.push(<pre key={`pre-${b}`} className="mt-2 text-xs bg-slate-50 dark:bg-slate-800 rounded-lg p-3 overflow-x-auto whitespace-pre-wrap">{code.trim()}</pre>);
        }
    }
    return out;
}

function CellValue({ col, value }) {
    const { formatCurrency } = useCurrencyFormatter();
    if (value === null || value === undefined || value === '') return <span className="text-slate-400">—</span>;
    if (col.type === 'currency') return <span className="tabular-nums">{formatCurrency(Number(value))}</span>;
    if (col.type === 'number') return <span className="tabular-nums">{Number(value).toLocaleString()}</span>;
    return <span>{String(value)}</span>;
}

function ResultTable({ table }) {
    if (!table?.columns?.length || !table?.rows?.length) return null;
    return (
        <div className="mt-2 overflow-x-auto rounded-lg border border-slate-200 dark:border-slate-700">
            <table className="min-w-full text-xs">
                <thead>
                    <tr className="bg-slate-50 dark:bg-slate-800/60 text-slate-500 dark:text-slate-400">
                        {table.columns.map((c) => (
                            <th key={c.key} className="px-3 py-2 text-left font-semibold whitespace-nowrap">{c.label}</th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                    {table.rows.map((row, i) => (
                        <tr key={i} className="text-slate-700 dark:text-slate-300">
                            {table.columns.map((c) => (
                                <td key={c.key} className="px-3 py-2 whitespace-nowrap"><CellValue col={c} value={row[c.key]} /></td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

export default function AssistantPage({ onNavigate, user }) {
    const t = useT();
    const toast = useToast();
    const { formatDateTime } = useDateFormatter();

    const SUGGESTIONS = [
        t('What were my total sales today?'),
        t('Which products are low on stock?'),
        t('What stock is expiring in the next 30 days?'),
        t('Which customers owe me money?'),
        t('Total expenses by category this month?'),
        t('Which registers are open right now?'),
        t('Who is on leave this week?'),
        t('How many employees do we have?'),
        t("What's this month's payroll?"),
        t('Show the latest payslips'),
        t('Show me a diagram of the sales process'),
    ];

    const SUMMARY_LABELS = {
        name: t('Name'), email: t('Email'), phone: t('Phone'), role: t('Role'),
        status: t('Status'), role_expires_at: t('Role expires'), department_id: t('Department'),
        employee_id: t('Employee'), company_ids: t('Companies'), branch_ids: t('Branches'),
        currently_locked: t('Currently locked'),
    };

    const [conversations, setConversations] = useState([]);
    const [convPage, setConvPage] = useState(1);
    const [convLastPage, setConvLastPage] = useState(1);
    const [listLoading, setListLoading] = useState(false);
    const [activeId, setActiveId] = useState(null);
    const [messages, setMessages] = useState([]); // {role:'user'|'assistant'|'error', text, tables, actions, flows, diagrams}
    const [input, setInput] = useState('');
    const [thinking, setThinking] = useState(false);
    const [chatLoading, setChatLoading] = useState(false);
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const [renameId, setRenameId] = useState(null);
    const [renameValue, setRenameValue] = useState('');
    const [createUser, setCreateUser] = useState(null); // user_create action payload
    const [createPassword, setCreatePassword] = useState('');
    const [createBusy, setCreateBusy] = useState(false);
    const [createError, setCreateError] = useState('');
    const listRef = useRef(null);
    const inputRef = useRef(null);

    const loadConversations = async (page = 1, append = false) => {
        setListLoading(true);
        try {
            const res = await axios.get('assistant/api/conversations', { params: { page } });
            const items = res.data?.data || [];
            setConversations((prev) => (append ? [...prev, ...items] : items));
            setConvPage(res.data?.current_page || 1);
            setConvLastPage(res.data?.last_page || 1);
        } catch {
            toast.error(t('Could not load chat history'));
        } finally {
            setListLoading(false);
        }
    };

    useEffect(() => {
        loadConversations(1);
    }, []);

    useEffect(() => {
        listRef.current?.scrollTo({ top: listRef.current.scrollHeight, behavior: 'smooth' });
    }, [messages, thinking]);

    const openConversation = async (id) => {
        if (thinking || id === activeId) return;
        setActiveId(id);
        setDrawerOpen(false);
        setMessages([]);
        setChatLoading(true);
        try {
            const res = await axios.get(`assistant/api/conversations/${id}`);
            setMessages((res.data?.data?.messages || []).map((m) => ({
                role: m.role,
                text: m.text,
                tables: m.tables || [],
                actions: m.actions || [],
                flows: m.flows || [],
                diagrams: m.diagrams || [],
            })));
        } catch (err) {
            toast.error(err.response?.data?.message || t('Could not open that chat'));
            setActiveId(null);
        } finally {
            setChatLoading(false);
        }
    };

    const newChat = () => {
        if (thinking) return;
        setActiveId(null);
        setMessages([]);
        setDrawerOpen(false);
        inputRef.current?.focus();
    };

    const send = async (question) => {
        const q = (question ?? input).trim();
        if (!q || thinking) return;
        setInput('');
        const history = messages
            .filter((m) => m.role === 'user' || m.role === 'assistant')
            .slice(-12)
            .map((m) => ({ role: m.role, text: String(m.text || '').slice(0, 1000) }));
        setMessages((m) => [...m, { role: 'user', text: q }]);
        setThinking(true);
        try {
            const res = await axios.post('assistant/api/ask', {
                question: q,
                conversation_id: activeId,
                context: { history },
            });
            const d = res.data?.data || {};
            setMessages((m) => [...m, {
                role: 'assistant',
                text: d.answer || t('Done.'),
                tables: d.tables || [],
                actions: d.actions || [],
                flows: d.flows || [],
                diagrams: d.diagrams || [],
            }]);
            const newId = d.conversation_id || null;
            if (newId) {
                const stamp = new Date().toISOString();
                setConversations((prev) => {
                    const existing = prev.find((c) => c.id === newId);
                    const entry = { ...(existing || {}), id: newId, title: d.title || existing?.title || q.slice(0, 60), updated_at: stamp };
                    return [entry, ...prev.filter((c) => c.id !== newId)];
                });
                if (!activeId) setActiveId(newId);
            }
        } catch (err) {
            const msg = err.response?.data?.message || t('The assistant could not answer right now.');
            setMessages((m) => [...m, { role: 'error', text: msg }]);
            // A lazily-created chat may exist server-side even on failure —
            // refresh the sidebar so the unanswered question isn't lost.
            const cid = err.response?.data?.conversation_id;
            if (cid && !activeId) {
                setActiveId(cid);
                loadConversations(1);
            }
        } finally {
            setThinking(false);
            inputRef.current?.focus();
        }
    };

    const confirmDelete = async () => {
        if (!deleteTarget) return;
        setDeleting(true);
        try {
            await axios.delete(`assistant/api/conversations/${deleteTarget.id}`);
            setConversations((prev) => prev.filter((c) => c.id !== deleteTarget.id));
            if (deleteTarget.id === activeId) newChat();
            toast.success(t('Chat deleted'));
        } catch (err) {
            toast.error(err.response?.data?.message || t('Delete failed'));
        } finally {
            setDeleting(false);
            setDeleteTarget(null);
        }
    };

    const openCreateUser = (action) => {
        setCreateUser(action);
        setCreatePassword('');
        setCreateError('');
    };

    const submitCreateUser = async () => {
        if (!createUser || createBusy || !createPassword) return;
        const isReset = createUser.type === 'user_password_reset';
        setCreateBusy(true);
        setCreateError('');
        try {
            const res = await axios.post(
                isReset ? 'assistant/api/users/password-reset-confirm' : 'assistant/api/users/create-confirm',
                isReset
                    ? { reset_token: createUser.reset_token, password: createPassword }
                    : { creation_token: createUser.creation_token, password: createPassword }
            );
            const d = res.data || {};
            const suffix = d.role_pending_approval ? ` ${t('The role assignment is pending approval by another manager.')}` : '';
            setMessages((m) => [...m, { role: 'assistant', text: `${d.message || (isReset ? t('Password reset.') : t('User created.'))} ${d.data?.name || ''} ${d.data?.email || ''}.${suffix}` }]);
            setCreateUser(null);
        } catch (err) {
            const status = err.response?.status;
            setCreateError(err.response?.data?.message || (status === 404 ? t('The preview expired — ask the assistant to prepare it again.') : t('Could not complete this action.')));
        } finally {
            setCreateBusy(false);
        }
    };

    const submitRename = async () => {
        const title = renameValue.trim();
        const id = renameId;
        setRenameId(null);
        if (!title || !id) return;
        try {
            const res = await axios.patch(`assistant/api/conversations/${id}`, { title });
            setConversations((prev) => prev.map((c) => (c.id === id ? { ...c, title: res.data?.data?.title || title } : c)));
        } catch (err) {
            toast.error(err.response?.data?.message || t('Rename failed'));
        }
    };

    const onKeyDown = (e) => {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            send();
        }
    };

    const empty = messages.length === 0 && !chatLoading;

    const sidebar = (
        <div className="flex flex-col h-full w-72 bg-white dark:bg-slate-900 border-r border-slate-200 dark:border-slate-800">
            <div className="p-3">
                <button
                    onClick={newChat}
                    className="w-full inline-flex items-center justify-center gap-2 px-3 py-2.5 rounded-xl bg-indigo-600 text-white text-sm font-semibold hover:bg-indigo-700 transition shadow-sm"
                >
                    <Plus className="w-4 h-4" />
                    {t('New Chat')}
                </button>
            </div>
            <div className="flex-1 overflow-y-auto px-2 pb-3 space-y-0.5">
                {conversations.length === 0 && !listLoading && (
                    <p className="px-3 py-6 text-xs text-slate-400 text-center">{t('No chats yet — ask your first question.')}</p>
                )}
                {conversations.map((c) => (
                    <div
                        key={c.id}
                        className={`group relative flex items-center gap-2 rounded-lg px-3 py-2 cursor-pointer transition ${
                            c.id === activeId
                                ? 'bg-indigo-50 dark:bg-indigo-500/10 text-indigo-700 dark:text-indigo-300'
                                : 'text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800'
                        }`}
                        onClick={() => (renameId === c.id ? null : openConversation(c.id))}
                    >
                        <MessageSquare className="w-3.5 h-3.5 flex-shrink-0 opacity-60" />
                        {renameId === c.id ? (
                            <div className="flex-1 flex items-center gap-1 min-w-0" onClick={(e) => e.stopPropagation()}>
                                <input
                                    autoFocus
                                    value={renameValue}
                                    onChange={(e) => setRenameValue(e.target.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') submitRename();
                                        if (e.key === 'Escape') setRenameId(null);
                                    }}
                                    className="flex-1 min-w-0 px-1.5 py-0.5 text-xs rounded border border-indigo-300 dark:border-indigo-500/40 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 outline-none"
                                />
                                <button onClick={submitRename} className="p-1 text-emerald-600 hover:bg-emerald-50 dark:hover:bg-emerald-500/10 rounded" aria-label={t('Save name')}><Check className="w-3.5 h-3.5" /></button>
                                <button onClick={() => setRenameId(null)} className="p-1 text-slate-400 hover:bg-slate-200 dark:hover:bg-slate-700 rounded" aria-label={t('Cancel')}><X className="w-3.5 h-3.5" /></button>
                            </div>
                        ) : (
                            <>
                                <div className="flex-1 min-w-0">
                                    <p className="text-xs font-medium truncate">{c.title}</p>
                                    <p className="text-[10px] text-slate-400 truncate">{formatDateTime(c.updated_at)}</p>
                                </div>
                                <div className="hidden group-hover:flex items-center gap-0.5 flex-shrink-0" onClick={(e) => e.stopPropagation()}>
                                    <button
                                        onClick={() => { setRenameId(c.id); setRenameValue(c.title); }}
                                        className="p-1 rounded text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 dark:hover:bg-indigo-500/10"
                                        aria-label={t('Rename chat')}
                                    >
                                        <Pencil className="w-3.5 h-3.5" />
                                    </button>
                                    <button
                                        onClick={() => setDeleteTarget(c)}
                                        className="p-1 rounded text-slate-400 hover:text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-500/10"
                                        aria-label={t('Delete chat')}
                                    >
                                        <Trash2 className="w-3.5 h-3.5" />
                                    </button>
                                </div>
                            </>
                        )}
                    </div>
                ))}
                {listLoading && (
                    <div className="flex justify-center py-4 text-slate-400"><Loader2 className="w-4 h-4 animate-spin" /></div>
                )}
                {convPage < convLastPage && !listLoading && (
                    <button
                        onClick={() => loadConversations(convPage + 1, true)}
                        className="w-full mt-2 px-3 py-1.5 text-xs font-medium text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-300 transition"
                    >
                        {t('Show older chats')}
                    </button>
                )}
            </div>
        </div>
    );

    return (
        <div className="flex h-[calc(100vh-9rem)] lg:h-[calc(100vh-11rem)]">
            {/* desktop sidebar */}
            <div className="hidden lg:block flex-shrink-0">{sidebar}</div>

            {/* mobile drawer */}
            {drawerOpen && (
                <div className="fixed inset-0 z-40 lg:hidden">
                    <div className="absolute inset-0 bg-black/40" onClick={() => setDrawerOpen(false)} />
                    <div className="absolute inset-y-0 left-0 shadow-xl">{sidebar}</div>
                </div>
            )}

            {/* chat pane */}
            <div className="flex-1 flex flex-col min-w-0 w-full lg:px-6">
                {/* header */}
                <div className="flex items-center gap-3 pb-4 border-b border-slate-200 dark:border-slate-800">
                    <button
                        onClick={() => setDrawerOpen(true)}
                        className="lg:hidden w-9 h-9 rounded-lg border border-slate-200 dark:border-slate-700 text-slate-500 dark:text-slate-300 flex items-center justify-center"
                        aria-label={t('Chat history')}
                    >
                        <History className="w-4 h-4" />
                    </button>
                    <span className="w-10 h-10 rounded-xl bg-gradient-to-br from-indigo-500 to-violet-600 text-white flex items-center justify-center shadow-lg">
                        <Bot className="w-5 h-5" />
                    </span>
                    <div className="flex-1 min-w-0">
                        <h1 className="text-lg font-bold text-slate-900 dark:text-white flex items-center gap-2">
                            {t('AI Assistant')}
                            <Sparkles className="w-4 h-4 text-amber-400" />
                        </h1>
                        <p className="text-xs text-slate-400 truncate">{user?.is_superadmin ? t('Ask anything about your business — answers use only your scoped data.') : t('Ask anything about your business — answers use only your company\'s scoped data.')}</p>
                    </div>
                    <button
                        onClick={newChat}
                        className="lg:hidden w-9 h-9 rounded-lg border border-slate-200 dark:border-slate-700 text-slate-500 dark:text-slate-300 flex items-center justify-center"
                        aria-label={t('New chat')}
                    >
                        <Plus className="w-4 h-4" />
                    </button>
                </div>

                {/* messages */}
                <div ref={listRef} className="flex-1 overflow-y-auto py-4 space-y-4">
                    {chatLoading && (
                        <div className="h-full flex items-center justify-center text-slate-400">
                            <Loader2 className="w-5 h-5 animate-spin" />
                        </div>
                    )}

                    {empty && (
                        <div className="h-full flex flex-col items-center justify-center text-center px-4">
                            <span className="w-14 h-14 rounded-2xl bg-indigo-50 dark:bg-indigo-500/10 text-indigo-500 flex items-center justify-center">
                                <Sparkles className="w-7 h-7" />
                            </span>
                            <h2 className="mt-4 text-base font-semibold text-slate-800 dark:text-slate-200">{t('Ask me about your numbers')}</h2>
                            <p className="mt-1 text-sm text-slate-400 max-w-md">{t('Sales, stock, expiry, credit, purchases, expenses, registers, staff — or how to get things done.')}</p>
                            <div className="mt-5 flex flex-wrap justify-center gap-2 max-w-2xl">
                                {SUGGESTIONS.map((s) => (
                                    <button
                                        key={s}
                                        onClick={() => send(s)}
                                        className="px-3 py-1.5 rounded-full text-xs font-medium bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:border-indigo-400 hover:text-indigo-600 dark:hover:text-indigo-300 transition"
                                    >
                                        {s}
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}

                    {messages.map((m, i) => (
                        <div key={i} className={`flex gap-3 ${m.role === 'user' ? 'justify-end' : 'justify-start'}`}>
                            {m.role !== 'user' && (
                                <span className="w-8 h-8 rounded-lg bg-gradient-to-br from-indigo-500 to-violet-600 text-white flex items-center justify-center flex-shrink-0 mt-0.5">
                                    <Bot className="w-4 h-4" />
                                </span>
                            )}
                            <div className={`max-w-[85%] rounded-2xl px-4 py-3 text-sm leading-relaxed ${
                                m.role === 'user'
                                    ? 'bg-indigo-600 text-white rounded-br-md'
                                    : m.role === 'error'
                                        ? 'bg-rose-50 dark:bg-rose-500/10 text-rose-700 dark:text-rose-300 border border-rose-200 dark:border-rose-500/30 rounded-bl-md'
                                        : 'bg-white dark:bg-slate-900 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-slate-800 rounded-bl-md shadow-sm'
                            }`}>
                                {renderText(m.text)}
                                {m.diagrams?.map((d, di) => <MermaidDiagram key={`d-${di}`} code={d} />)}
                                {m.flows?.map((f, fi) => <FlowSteps key={fi} flow={f} />)}
                                {m.tables?.map((t, ti) => <ResultTable key={ti} table={t} />)}
                                {m.actions?.filter((a) => a.type === 'navigate').map((a, ai) => (
                                    <button
                                        key={ai}
                                        onClick={() => onNavigate?.(a.key)}
                                        className="mt-2 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-indigo-50 dark:bg-indigo-500/10 text-indigo-600 dark:text-indigo-300 text-xs font-semibold hover:bg-indigo-100 dark:hover:bg-indigo-500/20 transition"
                                    >
                                        {t('Go to {label}', { label: a.label })}
                                        <ArrowRight className="w-3.5 h-3.5" />
                                    </button>
                                ))}
                                {m.actions?.filter((a) => ['user_create', 'user_password_reset'].includes(a.type)).map((a, ai) => (
                                    <button
                                        key={`uc-${ai}`}
                                        onClick={() => openCreateUser(a)}
                                        className="mt-2 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-violet-50 dark:bg-violet-500/10 text-violet-700 dark:text-violet-300 text-xs font-semibold hover:bg-violet-100 dark:hover:bg-violet-500/20 transition"
                                    >
                                        {a.label || t('Review and create user')}
                                        <ArrowRight className="w-3.5 h-3.5" />
                                    </button>
                                ))}
                                {m.actions?.filter((a) => a.type === 'link').map((a, ai) => (
                                    <a
                                        key={`l-${ai}`}
                                        href={a.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="mt-2 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 text-xs font-semibold hover:bg-emerald-100 dark:hover:bg-emerald-500/20 transition"
                                    >
                                        {a.label}
                                        <ArrowRight className="w-3.5 h-3.5" />
                                    </a>
                                ))}
                            </div>
                            {m.role === 'user' && (
                                <span className="w-8 h-8 rounded-lg bg-slate-200 dark:bg-slate-700 text-slate-500 dark:text-slate-300 flex items-center justify-center flex-shrink-0 mt-0.5">
                                    <User className="w-4 h-4" />
                                </span>
                            )}
                        </div>
                    ))}

                    {thinking && (
                        <div className="flex gap-3">
                            <span className="w-8 h-8 rounded-lg bg-gradient-to-br from-indigo-500 to-violet-600 text-white flex items-center justify-center flex-shrink-0">
                                <Bot className="w-4 h-4" />
                            </span>
                            <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl rounded-bl-md px-4 py-3 text-sm text-slate-400 flex items-center gap-2 shadow-sm">
                                <Loader2 className="w-4 h-4 animate-spin" />
                                {t('Looking that up…')}
                            </div>
                        </div>
                    )}
                </div>

                {/* input */}
                <div className="pt-3 border-t border-slate-200 dark:border-slate-800">
                    <div className="flex items-end gap-2 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-2xl px-4 py-3 shadow-sm focus-within:border-indigo-400 focus-within:ring-2 focus-within:ring-indigo-500/20 transition">
                        <textarea
                            ref={inputRef}
                            value={input}
                            onChange={(e) => {
                                setInput(e.target.value);
                                e.target.style.height = 'auto';
                                e.target.style.height = Math.min(e.target.scrollHeight, 160) + 'px';
                            }}
                            onKeyDown={onKeyDown}
                            rows={1}
                            placeholder={t('Ask a question — e.g. “Top 10 products this month?”')}
                            className="flex-1 resize-none bg-transparent text-sm text-slate-700 dark:text-slate-200 placeholder-slate-400 outline-none overflow-y-auto"
                            style={{ minHeight: '1.5rem', maxHeight: '10rem' }}
                        />
                        <button
                            onClick={() => send()}
                            disabled={thinking || !input.trim()}
                            className="w-9 h-9 rounded-xl bg-indigo-600 text-white flex items-center justify-center hover:bg-indigo-700 disabled:opacity-40 disabled:cursor-not-allowed transition flex-shrink-0"
                            aria-label={t('Send')}
                        >
                            {thinking ? <Loader2 className="w-4 h-4 animate-spin" /> : <Send className="w-4 h-4" />}
                        </button>
                    </div>
                    <p className="mt-2 text-[11px] text-slate-400 text-center">{t('The assistant sees data your permissions allow and can create records its tools support. Enter sends, Shift+Enter for a new line.')}</p>
                </div>
            </div>

            <DeleteConfirmation
                isOpen={!!deleteTarget}
                title={t('Delete this chat?')}
                message={deleteTarget ? t('“{title}” and all its messages will be permanently deleted.', { title: deleteTarget.title }) : ''}
                onConfirm={confirmDelete}
                onCancel={() => setDeleteTarget(null)}
                loading={deleting}
            />

            {createUser && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" onClick={() => !createBusy && setCreateUser(null)}>
                    <div className="w-full max-w-md rounded-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 shadow-xl" onClick={(e) => e.stopPropagation()}>
                        <div className="px-5 py-4 border-b border-slate-200 dark:border-slate-800">
                            <h3 className="text-sm font-semibold text-slate-800 dark:text-slate-100">{createUser.type === 'user_password_reset' ? t('Review and reset password') : t('Review and create user')}</h3>
                            <p className="text-[11px] text-slate-400 mt-0.5">{createUser.type === 'user_password_reset' ? t('A new password will be set for the account below. Any sign-in lockout clears and that person\'s other sessions end.') : t('The account below will be created exactly as reviewed. Elevated roles may still require another manager\'s approval.')}</p>
                        </div>
                        <div className="px-5 py-4 space-y-3 max-h-72 overflow-y-auto">
                            <dl className="space-y-1.5">
                                {Object.entries(createUser.summary || {}).map(([k, v]) => (
                                    <div key={k} className="flex justify-between gap-4 text-xs">
                                        <dt className="text-slate-400 capitalize">{SUMMARY_LABELS[k] || k.replaceAll('_', ' ')}</dt>
                                        <dd className="text-slate-700 dark:text-slate-200 text-right break-all">{Array.isArray(v) ? v.join(', ') || '—' : String(v ?? '—')}</dd>
                                    </div>
                                ))}
                            </dl>
                            <div>
                                <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">{createUser.type === 'user_password_reset' ? t('New password') : t('New account password')}</label>
                                <input
                                    type="password"
                                    value={createPassword}
                                    onChange={(e) => setCreatePassword(e.target.value)}
                                    autoComplete="new-password"
                                    className="w-full px-3 py-2 border border-slate-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-slate-800 dark:text-slate-100 focus:ring-2 focus:ring-violet-500 outline-none"
                                    placeholder={t('Enter the password for this account')}
                                />
                                <p className="mt-1 text-[10px] text-slate-400">{t('Entered directly to the server — never part of the chat.')}</p>
                            </div>
                            {createError && <p className="text-xs text-rose-600 dark:text-rose-400">{createError}</p>}
                        </div>
                        <div className="px-5 py-4 border-t border-slate-200 dark:border-slate-800 flex justify-end gap-2">
                            <button onClick={() => setCreateUser(null)} disabled={createBusy} className="px-3 py-1.5 text-xs font-medium rounded-lg text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 disabled:opacity-40">{t('Cancel')}</button>
                            <button
                                onClick={submitCreateUser}
                                disabled={createBusy || !createPassword}
                                className="px-3 py-1.5 text-xs font-semibold rounded-lg bg-violet-600 text-white hover:bg-violet-700 disabled:opacity-40 flex items-center gap-1.5"
                            >
                                {createBusy && <Loader2 className="w-3 h-3 animate-spin" />}
                                {createUser.type === 'user_password_reset' ? t('Reset password') : t('Create user')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
