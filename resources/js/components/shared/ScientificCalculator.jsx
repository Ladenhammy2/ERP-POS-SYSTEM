import React, { useEffect, useRef, useState } from 'react';
import { Calculator, Delete } from 'lucide-react';
import { useLocale } from './LocaleProvider';

// Safe expression evaluator — recursive descent, no eval().
// Grammar: expr -> term (('+'|'-') term)* | term -> power (('*'|'/') power)*
//          power -> unary ('^' power)? | unary -> ('+'|'-') unary | postfix
//          postfix -> primary ('!'|'%')* | primary -> num | '(' expr ')' | func '(' expr ')' | const
const FUNCTIONS = {
    sin: (x, deg) => Math.sin(deg ? (x * Math.PI) / 180 : x),
    cos: (x, deg) => Math.cos(deg ? (x * Math.PI) / 180 : x),
    tan: (x, deg) => Math.tan(deg ? (x * Math.PI) / 180 : x),
    asin: (x, deg) => (deg ? (Math.asin(x) * 180) / Math.PI : Math.asin(x)),
    acos: (x, deg) => (deg ? (Math.acos(x) * 180) / Math.PI : Math.acos(x)),
    atan: (x, deg) => (deg ? (Math.atan(x) * 180) / Math.PI : Math.atan(x)),
    ln: (x) => Math.log(x),
    log: (x) => Math.log10(x),
    sqrt: (x) => Math.sqrt(x),
    abs: (x) => Math.abs(x),
    exp: (x) => Math.exp(x),
};

const CONSTANTS = { PI: Math.PI, e: Math.E };

const factorial = (n) => {
    if (n < 0 || !Number.isInteger(n) || n > 170) throw new Error('bad factorial');
    let r = 1;
    for (let i = 2; i <= n; i++) r *= i;
    return r;
};

const evaluate = (input, deg) => {
    // Normalize display glyphs to ASCII, then tokenize.
    const src = input
        .replace(/\s/g, '')
        .replace(/×/g, '*')
        .replace(/÷/g, '/')
        .replace(/−/g, '-')
        .replace(/√/g, 'sqrt')
        .replace(/π/g, 'PI');
    if (!src) return null;
    const raw = src.match(/\d+\.?\d*(?:[eE][+-]?\d+)?|[a-zA-Z]+|[+\-*/^()%!]/g) || [];
    if (!raw.length || raw.join('') !== src) throw new Error('bad expression');
    // Implicit multiplication: "2π", "3sin(", "(2)(3)", "(2)3", "5!(2)".
    const tokens = [];
    raw.forEach((tok, i) => {
        const prev = raw[i - 1];
        const closesExpr =
            prev !== undefined &&
            (/\d$/.test(prev) || prev === ')' || prev === '!' || prev === '%' || prev === 'PI' || prev === 'e');
        const opensExpr = /^[a-zA-Z(]/.test(tok) || /^\d/.test(tok);
        if (opensExpr && closesExpr) tokens.push('*');
        tokens.push(tok);
    });

    let pos = 0;
    const peek = () => tokens[pos];
    const next = () => tokens[pos++];
    const expectClose = () => {
        if (next() !== ')') throw new Error('missing )');
    };

    const parseExpr = () => {
        let v = parseTerm();
        while (peek() === '+' || peek() === '-') v = next() === '+' ? v + parseTerm() : v - parseTerm();
        return v;
    };
    const parseTerm = () => {
        let v = parsePower();
        while (peek() === '*' || peek() === '/') v = next() === '*' ? v * parsePower() : v / parsePower();
        return v;
    };
    const parsePower = () => {
        const v = parseUnary();
        return peek() === '^' ? (next(), Math.pow(v, parsePower())) : v;
    };
    const parseUnary = () => {
        if (peek() === '-') return (next(), -parseUnary());
        if (peek() === '+') return (next(), parseUnary());
        return parsePostfix();
    };
    const parsePostfix = () => {
        let v = parsePrimary();
        while (peek() === '!' || peek() === '%') v = next() === '!' ? factorial(v) : v / 100;
        return v;
    };
    const parsePrimary = () => {
        const tok = next();
        if (tok === undefined) throw new Error('unexpected end');
        if (tok === '(') {
            const v = parseExpr();
            expectClose();
            return v;
        }
        if (/^[a-zA-Z]+$/.test(tok)) {
            if (tok in CONSTANTS) return CONSTANTS[tok];
            if (!(tok in FUNCTIONS)) throw new Error(`unknown ${tok}`);
            if (next() !== '(') throw new Error('missing (');
            const arg = parseExpr();
            expectClose();
            return FUNCTIONS[tok](arg, deg);
        }
        const num = parseFloat(tok);
        if (Number.isNaN(num)) throw new Error('bad number');
        return num;
    };

    const value = parseExpr();
    if (pos !== tokens.length) throw new Error('trailing tokens');
    if (!Number.isFinite(value)) throw new Error('not finite');
    return value;
};

const formatResult = (v) => {
    const trimmed = parseFloat(v.toPrecision(12));
    if (trimmed !== 0 && (Math.abs(trimmed) >= 1e13 || Math.abs(trimmed) < 1e-9)) return trimmed.toExponential(7);
    return String(trimmed);
};

const FUNC_ENDINGS = ['sin(', 'cos(', 'tan(', 'asin(', 'acos(', 'atan(', 'ln(', 'log(', 'sqrt(', 'abs(', 'exp('];

export default function ScientificCalculator() {
    const [open, setOpen] = useState(false);
    const [expr, setExpr] = useState('');
    const [result, setResult] = useState(null); // string once '=' pressed
    const [error, setError] = useState(false);
    const [deg, setDeg] = useState(true);
    const wrapRef = useRef(null);
    const { t } = useLocale();

    useEffect(() => {
        const onDown = (e) => {
            if (wrapRef.current && !wrapRef.current.contains(e.target)) setOpen(false);
        };
        document.addEventListener('mousedown', onDown);
        return () => document.removeEventListener('mousedown', onDown);
    }, []);

    const append = (s) => {
        setError(false);
        if (result !== null) {
            // After '=': a digit/paren/func starts fresh, an operator continues from the answer.
            if (/^[0-9.(]$|^[a-zA-Z]/.test(s)) setExpr(s);
            else setExpr(result + s);
            setResult(null);
            return;
        }
        setExpr((prev) => prev + s);
    };

    const backspace = () => {
        setError(false);
        setResult(null);
        setExpr((prev) => {
            const ending = FUNC_ENDINGS.find((f) => prev.endsWith(f));
            return prev.slice(0, prev.length - (ending ? ending.length : 1));
        });
    };

    const clear = () => {
        setExpr('');
        setResult(null);
        setError(false);
    };

    const applyToWhole = (fn) => {
        // x² / 1/x act on the whole current value, like a handheld's display key.
        setError(false);
        setResult(null);
        setExpr((prev) => (prev ? fn(prev) : ''));
    };

    const equals = () => {
        if (!expr) return;
        try {
            setResult(formatResult(evaluate(expr, deg)));
            setError(false);
        } catch {
            setResult(null);
            setError(true);
        }
    };

    const press = (key) => {
        if (key === '=') return equals();
        if (key === 'AC') return clear();
        if (key === '⌫') return backspace();
        if (key === 'x²') return applyToWhole((e) => `(${e})^2`);
        if (key === '1/x') return applyToWhole((e) => `1/(${e})`);
        if (key === '±') return applyToWhole((e) => `-(${e})`);
        append(key);
    };

    // Live preview: evaluate quietly while typing so the result line stays
    // fresh. Unclosed parens are auto-closed for the preview only.
    const preview = (() => {
        if (result !== null || !expr || !/[0-9)π!%e]$/.test(expr.trimEnd())) return null;
        const openParens = (expr.match(/\(/g) || []).length - (expr.match(/\)/g) || []).length;
        for (let i = 0; i <= Math.max(openParens, 0); i++) {
            try {
                return formatResult(evaluate(expr + ')'.repeat(i), deg));
            } catch {
                // keep trying with more closers
            }
        }
        return null;
    })();

    // Keyboard entry while open.
    useEffect(() => {
        if (!open) return undefined;
        const onKey = (e) => {
            const map = { '*': '×', '/': '÷', '-': '−', '+': '+', '^': '^', '(': '(', ')': ')', '.': '.', '%': '%', '!': '!' };
            if (/^[0-9]$/.test(e.key)) append(e.key);
            else if (map[e.key]) append(map[e.key]);
            else if (e.key === 'Enter' || e.key === '=') { e.preventDefault(); equals(); }
            else if (e.key === 'Backspace') backspace();
            else if (e.key === 'Escape') setOpen(false);
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    const sciBtn = 'py-2 text-xs font-medium rounded-lg bg-gray-50 dark:bg-slate-800 text-gray-600 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-700 transition';
    const numBtn = 'py-2.5 text-base font-semibold rounded-lg bg-gray-50 dark:bg-slate-800 text-gray-800 dark:text-slate-100 hover:bg-gray-100 dark:hover:bg-slate-700 transition';
    const opBtn = 'py-2.5 text-base font-semibold rounded-lg bg-indigo-50 dark:bg-indigo-900/25 text-indigo-700 dark:text-indigo-300 hover:bg-indigo-100 dark:hover:bg-indigo-900/40 transition';
    const utilBtn = 'py-2.5 text-sm font-semibold rounded-lg bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-300 hover:bg-amber-100 dark:hover:bg-amber-900/30 transition';

    const sciKeys = [
        ['sin(', 'sin'], ['cos(', 'cos'], ['tan(', 'tan'], ['ln(', 'ln'], ['log(', 'log'],
        ['asin(', 'sin⁻¹'], ['acos(', 'cos⁻¹'], ['atan(', 'tan⁻¹'], ['exp(', 'eˣ'], ['abs(', '|x|'],
        ['√(', '√'], ['x²', 'x²'], ['^', 'xʸ'], ['1/x', '1/x'], ['!', 'n!'],
        ['π', 'π'], ['e', 'e'], ['(', '('], [')', ')'], ['%', '%'],
    ];
    const padKeys = [
        ['7', numBtn], ['8', numBtn], ['9', numBtn], ['÷', opBtn], ['⌫', utilBtn],
        ['4', numBtn], ['5', numBtn], ['6', numBtn], ['×', opBtn], ['AC', utilBtn],
        ['1', numBtn], ['2', numBtn], ['3', numBtn], ['−', opBtn], ['±', utilBtn],
        ['0', numBtn], ['.', numBtn], ['=', 'py-2.5 text-base font-semibold rounded-lg bg-indigo-600 text-white hover:bg-indigo-700 transition col-span-2'], ['+', opBtn],
    ];

    return (
        <div className="relative" ref={wrapRef}>
            <button
                onClick={() => setOpen((v) => !v)}
                className="p-2 text-gray-500 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800 rounded-lg transition"
                title={t('Calculator')}
            >
                <Calculator className="w-5 h-5" />
            </button>

            {open && (
                <div className="fixed left-3 right-3 top-16 z-50 sm:absolute sm:left-auto sm:end-0 sm:right-auto sm:top-auto sm:mt-2 sm:w-[21rem] bg-white dark:bg-slate-900 border border-gray-200 dark:border-slate-700 rounded-xl shadow-lg overflow-hidden">
                    <div dir="ltr">
                        <div className="flex items-center justify-between px-4 py-2.5 border-b border-gray-100 dark:border-slate-800">
                            <span className="text-sm font-semibold text-gray-700 dark:text-slate-200">{t('Calculator')}</span>
                            <button
                                onClick={() => setDeg((v) => !v)}
                                className="px-2 py-1 text-[11px] font-bold rounded-md bg-indigo-50 dark:bg-indigo-900/25 text-indigo-700 dark:text-indigo-300 hover:bg-indigo-100 dark:hover:bg-indigo-900/40 transition"
                                title={t('Angle unit')}
                            >
                                {deg ? 'DEG' : 'RAD'}
                            </button>
                        </div>

                        <div className="px-4 pt-3 pb-2 text-right">
                            <div className="min-h-[1.5rem] text-sm text-gray-500 dark:text-slate-400 font-mono break-all">
                                {expr || '0'}
                            </div>
                            <div className={`min-h-[2rem] text-2xl font-semibold font-mono break-all ${error ? 'text-red-500' : 'text-gray-900 dark:text-white'}`}>
                                {error ? t('Error') : (result ?? preview ?? '')}
                            </div>
                        </div>

                        <div className="grid grid-cols-5 gap-1.5 px-3 pb-1.5">
                            {sciKeys.map(([key, label]) => (
                                <button key={label} onClick={() => press(key)} className={sciBtn}>{label}</button>
                            ))}
                        </div>

                        <div className="grid grid-cols-5 gap-1.5 px-3 pb-3">
                            {padKeys.map(([key, cls]) => (
                                <button key={key} onClick={() => press(key)} className={cls}>
                                    {key === '⌫' ? <Delete className="w-4 h-4 mx-auto" /> : key}
                                </button>
                            ))}
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
