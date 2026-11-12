/* eslint-disable */
// One-shot: add the amber accent strip to report-page section cards and
// flatten DataTables nested inside those cards (card={false}).
const fs = require('fs');
const path = require('path');

const dir = path.join(__dirname, '..', 'resources', 'js', 'modules', 'posbot', 'reports', 'pages');
const files = fs.readdirSync(dir).filter((f) => f.endsWith('.jsx'));

const STRIP_CLIP = '<div aria-hidden="true" className="h-1 bg-amber-400" />';
const stripBleed = (p) => `<div aria-hidden="true" className="h-1 bg-amber-400 rounded-t-xl -mt-${p} -mx-${p} mb-4" />`;

let totalWrap = 0, totalPad = 0, totalCardFalse = 0, skipped = [];

for (const file of files) {
    const fp = path.join(dir, file);
    let src = fs.readFileSync(fp, 'utf8');

    // 1) overflow-hidden section wrappers -> clipped strip
    const before1 = src;
    src = src.replace(
        /(rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">)/g,
        `$1${STRIP_CLIP}`
    );
    totalWrap += (src.match(/h-1 bg-amber-400" \/>/g) || []).length
        - (before1.match(/h-1 bg-amber-400" \/>/g) || []).length;

    // 2) padded cards -> bleed strip sized to the padding
    for (const p of ['6', '4', '12']) {
        const re = new RegExp(`(rounded-xl border border-slate-200 dark:border-slate-800 p-${p}">)`, 'g');
        const before = (src.match(re) || []).length;
        src = src.replace(re, `$1${stripBleed(p)}`);
        if (before) totalPad += before;
    }

    // 3) DataTables nested inside section cards (indent >= 16) -> card={false}
    const lines = src.split('\n');
    const out = [];
    for (let i = 0; i < lines.length; i++) {
        out.push(lines[i]);
        const m = lines[i].match(/^(\s{16,})<DataTable\s*$/);
        if (m) {
            // Skip if the element already sets card= within its prop block
            const block = lines.slice(i + 1, i + 40).join('\n');
            const end = block.indexOf('/>');
            const props = end === -1 ? block : block.slice(0, end);
            if (!/\bcard\s*=/.test(props)) {
                out.push(' '.repeat(m[1].length + 4) + 'card={false}');
                totalCardFalse++;
            } else {
                skipped.push(`${file}:${i + 1}`);
            }
        }
    }
    src = out.join('\n');

    fs.writeFileSync(fp, src);
}
console.log(`wrappers stripped: ${totalWrap}, padded cards: ${totalPad}, card={false} added: ${totalCardFalse}`);
console.log('already had card=: ', skipped.join(', ') || 'none');
