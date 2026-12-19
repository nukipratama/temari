#!/usr/bin/env node

/*
 * Build-output guard: keeps heavy vendor code off the first-paint path.
 *
 * Rule 1 (entry groups): the entry reaches React through `react-vendor` and never
 *   reaches a lazy-only vendor group.
 * Rule 2 (route budget): a cold visit to each route stays under a gzipped ceiling.
 *
 * Names only the groups vite.config.ts names; Rolldown's own shared chunks are
 * named after a member module, so those names are neither unique nor stable.
 *
 * Standalone: no bundler, no Laravel. Requires a prior `npm run build`.
 *   node scripts/check-entry-chunks.mjs
 */

import { readFileSync, existsSync } from 'node:fs';
import { gzipSync } from 'node:zlib';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const buildDir = path.join(root, 'public/build');
const manifestPath = path.join(buildDir, 'manifest.json');

const ENTRY = 'resources/js/app.tsx';

const REACT_GROUP = 'react-vendor';

/** Vendor groups that only a `lazy()` boundary may load; see docs/architecture/frontend-architecture.md. */
const LAZY_ONLY_GROUPS = ['charts', 'maps', 'base-ui'];

/*
 * Gzipped ceiling for a cold visit to a route: the entry closure plus that
 * page's own. Sized to catch a lazy-only engine (`charts` ~59KB, `maps` ~45KB)
 * turning into a static import.
 */
/*
 * One entry per screen a user can land on cold; each budget is the measured
 * weight plus ~10%. Operator pages (Devtools, Devtools/Design,
 * AiUsage) and the legal documents stay out.
 */
const ROUTE_BUDGETS_KB = [
    { name: 'Login', src: 'resources/js/pages/Auth/Login.tsx', budgetKb: 157 },
    {
        name: 'Onboarding',
        src: 'resources/js/pages/Onboarding/Index.tsx',
        budgetKb: 174,
    },
    { name: 'Today', src: 'resources/js/pages/Home.tsx', budgetKb: 200 },
    { name: 'Plan', src: 'resources/js/pages/Plan.tsx', budgetKb: 198 },
    { name: 'Race', src: 'resources/js/pages/Race.tsx', budgetKb: 176 },
    { name: 'Trends', src: 'resources/js/pages/Trends.tsx', budgetKb: 199 },
    { name: 'History', src: 'resources/js/pages/History.tsx', budgetKb: 196 },
    {
        name: 'Activity',
        src: 'resources/js/pages/Runs/Show.tsx',
        budgetKb: 201,
    },
    { name: 'Inbox', src: 'resources/js/pages/Inbox.tsx', budgetKb: 174 },
    { name: 'Profile', src: 'resources/js/pages/Profile.tsx', budgetKb: 186 },
    {
        name: 'Settings',
        src: 'resources/js/pages/Settings/Index.tsx',
        budgetKb: 195,
    },
];

if (!existsSync(manifestPath)) {
    fail([
        `No build manifest at ${path.relative(root, manifestPath)}`,
        '',
        'Run `npm run build` first — this guard inspects the built output.',
    ]);
}

const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));

/** Chunk keys reachable from `startKeys` by static imports only. */
function closure(startKeys) {
    const seen = new Set();
    const stack = [...startKeys];

    while (stack.length > 0) {
        const key = stack.pop();
        if (seen.has(key)) continue;
        seen.add(key);
        for (const imported of manifest[key]?.imports ?? [])
            stack.push(imported);
    }

    return seen;
}

/** Total raw + gzipped bytes of the JS in a set of chunk keys. */
function weigh(keys) {
    const chunks = [];
    let raw = 0;
    let gz = 0;

    for (const key of keys) {
        const chunk = manifest[key];
        if (!chunk?.file?.endsWith('.js')) continue;
        const bytes = readFileSync(path.join(buildDir, chunk.file));
        const gzipped = gzipSync(bytes, { level: 9 }).length;
        raw += bytes.length;
        gz += gzipped;
        chunks.push({
            name: chunk.name ?? chunk.file,
            file: chunk.file,
            raw: bytes.length,
            gz: gzipped,
        });
    }

    chunks.sort((a, b) => b.gz - a.gz);

    return { raw, gz, chunks };
}

const kb = (bytes) => (bytes / 1000).toFixed(1);

function fail(lines) {
    console.error(`\n[31m✗ Entry chunk guard[0m\n`);
    for (const line of lines) console.error(`  ${line}`);
    console.error('');
    process.exit(1);
}

if (!manifest[ENTRY]) {
    fail([
        `The manifest has no entry for ${ENTRY}. Did the Vite input list change?`,
    ]);
}

const problems = [];

// Rule 1 — React comes from its own group, and no lazy-only group is static.
const entryClosure = closure([ENTRY]);
const entryWeight = weigh(entryClosure);
const strays = entryWeight.chunks.filter((c) =>
    LAZY_ONLY_GROUPS.includes(c.name),
);
const reactSplit = entryWeight.chunks.some((c) => c.name === REACT_GROUP);

if (strays.length > 0 || !reactSplit) {
    problems.push(
        ...(reactSplit
            ? []
            : [
                  `The entry no longer reaches React through the ${REACT_GROUP} chunk.`,
              ]),
        ...(strays.length > 0
            ? [
                  `The entry chunk statically imports ${strays.length} lazy-only chunk(s):`,
                  ...strays.map(
                      (c) =>
                          `    • ${c.name}  (${c.file}, ${kb(c.raw)} kB raw / ${kb(c.gz)} kB gzipped)`,
                  ),
                  '',
                  '  Every route pays for these on first paint, including Login.',
              ]
            : []),
        '',
        '  Usual cause: a vendor chunk captured React transitively, so the entry',
        '  now reaches it. Give the React group a higher `priority` in',
        '  vite.config.ts, and never express the groups as `manualChunks` —',
        '  Rolldown collapses that into a single priority-0 group.',
        '  Otherwise, something imported statically should be behind `lazy()`.',
    );
}

// Rule 2 — a cold visit to these routes must stay under budget.
for (const route of ROUTE_BUDGETS_KB) {
    if (!manifest[route.src]) {
        problems.push(
            `Route ${route.name} (${route.src}) is missing from the manifest.`,
        );
        continue;
    }

    const weight = weigh(closure([ENTRY, route.src]));
    const budget = route.budgetKb * 1000;
    if (weight.gz <= budget) continue;

    problems.push(
        `${route.name} first paint is ${kb(weight.gz)} kB gzipped, over its ${route.budgetKb} kB budget by ${kb(weight.gz - budget)} kB.`,
        '  Heaviest chunks in its static closure:',
        ...weight.chunks
            .slice(0, 5)
            .map((c) => `    • ${c.name}  (${c.file}, ${kb(c.gz)} kB gzipped)`),
        '',
        '  Move whatever is new behind `lazy()`, or split the module that pulls',
        '  it in. Raise the budget only with a measurement that justifies it.',
    );
}

if (problems.length > 0) {
    fail(problems);
}

console.log('Entry chunk guard: first-paint closures within budget ✓');
console.log(
    `  entry  ${kb(entryWeight.raw)} kB raw / ${kb(entryWeight.gz)} kB gzipped  [${entryWeight.chunks.map((c) => c.name).join(', ')}]`,
);
for (const route of ROUTE_BUDGETS_KB) {
    const weight = weigh(closure([ENTRY, route.src]));
    console.log(
        `  ${route.name.padEnd(9)} ${kb(weight.raw)} kB raw / ${kb(weight.gz)} kB gzipped  (budget ${route.budgetKb} kB)`,
    );
}
