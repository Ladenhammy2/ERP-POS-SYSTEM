import assert from 'node:assert';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { price } from '../Resources/assets/js/pricingEngine.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

const fixturesPath = path.join(__dirname, 'fixtures', 'pricing_golden_cases.json');
const { cases } = JSON.parse(fs.readFileSync(fixturesPath, 'utf8'));

console.log(`Running ${cases.length} golden cases on JavaScript pricingEngine.js...`);

let passed = 0;
for (const testCase of cases) {
    const { input, expected, name } = testCase;
    const res = price(input);

    if (expected.totals) {
        for (const [key, val] of Object.entries(expected.totals)) {
            assert.strictEqual(
                res.totals[key],
                val,
                `Case '${name}' totals.${key} expected ${val}, got ${res.totals[key]}`
            );
        }
    }

    if (expected.loyalty) {
        for (const [key, val] of Object.entries(expected.loyalty)) {
            assert.strictEqual(
                res.loyalty[key],
                val,
                `Case '${name}' loyalty.${key} expected ${val}, got ${res.loyalty[key]}`
            );
        }
    }

    passed++;
}

console.log(`PASS: All ${passed} JavaScript golden cases verified identical to PHP engine!`);
