// One-off transform: split documentationContent.js into
//   resources/data/documentation.json  (canonical text — shipped, read by PHP)
//   documentationContent.js            (icons/images resolved over the JSON)
import fs from 'node:fs';

const jsPath = 'resources/js/modules/admin/docs/documentationContent.js';
const src = fs.readFileSync(jsPath, 'utf8');

const named = [];   // lucide icon identifiers
const images = {};  // import path -> local identifier
for (const m of src.matchAll(/import\s+([^;]+?)\s+from\s+'([^']+)'/g)) {
    const [ , clause, path ] = m;
    const def = clause.match(/^\{\s*([^}]+)\s*\}$/);
    if (def) {
        for (const part of def[1].split(',')) {
            if (!part.trim()) continue;
            const bits = part.trim().split(/\s+as\s+/);
            named.push({ name: bits[0].trim(), local: (bits[1] || bits[0]).trim() });
        }
    } else {
        const local = clause.trim();
        images[path] = local;
    }
}

// Eval the DOC_TOPICS literal: icons become their icon NAME, images their PATH.
const defs = [
    ...named.map(({ name, local }) => `const ${local} = ${JSON.stringify(name)};`),
    ...Object.entries(images).map(([p, l]) => `const ${l} = ${JSON.stringify(p.replace(/^\.\//, ''))};`),
].join('\n');
const expr = src.slice(src.indexOf('export const DOC_TOPICS'))
    .replace('export const DOC_TOPICS =', '').trim().replace(/;\s*$/, '');
const data = new Function(`${defs}\nreturn (${expr});`)();

fs.mkdirSync('resources/data', { recursive: true });
fs.writeFileSync('resources/data/documentation.json', JSON.stringify(data, null, 4) + '\n');

// Rebuild the JS module: same imports, JSON data, resolution maps.
const keepImports = src.match(/^import[^;]+;\n/gm).join('');
const iconsMap = named.map(({ name, local }) => `    ${JSON.stringify(name)}: ${local},`).join('\n');
const imagesMap = Object.entries(images).map(([p, l]) => `    ${JSON.stringify(p.replace(/^\.\//, ''))}: ${l},`).join('\n');

const out = `/**
 * documentationContent.js — user-guide content for the Documentation page.
 *
 * The text lives in resources/data/documentation.json — outside resources/js
 * so the deploy bundle ships it and the AI Assistant's documentation tools
 * read the SAME source of truth. This file only resolves what JSON cannot
 * carry: lucide icon components (by name) and bundled screenshots (by path).
 *
 * Screenshot regen: node scripts/docs-screenshot*.mjs — see the JSON's
 * sibling docs/<topic>/ folders; bullet labels reference the numbered badges.
 */
${keepImports}
import DOC_DATA from '../../../data/documentation.json';

const DOC_ICONS = {
${iconsMap}
};

const DOC_IMAGES = {
${imagesMap}
};

const resolveSection = (s) => ({
    ...s,
    icon: s.icon ? DOC_ICONS[s.icon] : undefined,
    image: s.image ? DOC_IMAGES[s.image] : undefined,
});

export const DOC_TOPICS = DOC_DATA.map((t) => ({
    ...t,
    icon: t.icon ? DOC_ICONS[t.icon] : undefined,
    hero: t.hero ? { ...t.hero, image: t.hero.image ? DOC_IMAGES[t.hero.image] : undefined } : t.hero,
    sections: (t.sections || []).map(resolveSection),
}));
`;
fs.writeFileSync(jsPath, out);
console.log(`Extracted ${data.length} topics → resources/data/documentation.json`);
