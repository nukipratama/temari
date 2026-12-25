import { chromium } from './playwright.mjs';
import { BASE, VIEWPORT_DEFS, login, discoverPageRoutes } from './lib.mjs';
import { HELPERS } from './scans.mjs';

const theme = globalThis.process.argv[2] ?? 'dark';

/**
 * Real rendered contrast, not token pairings: for every element that actually
 * paints text, resolve its effective background by walking ancestors and
 * compositing every translucent layer on the way, then score it.
 */
const AUDIT = `(() => {
  ${HELPERS}

  const flatten = (stack, base) => stack.reduceRight((out, layer) => over(layer, out), base);

  // What a black and a white page become behind glass, after its contrast() and brightness().
  const throughGlass = (filter) => {
    const amount = (name) => +(filter.match(new RegExp(name + '\\\\(([\\\\d.]+)'))?.[1] ?? 1);
    return [0, 255].map((v) => {
      const lit = ((v - 127.5) * amount('contrast') + 127.5) * amount('brightness');
      return Array(3).fill(Math.max(0, Math.min(255, lit)));
    });
  };

  // Every backdrop the text can sit on: one colour, or two extremes for glass.
  // Null means "cannot be resolved to a flat colour" -- a gradient, image, map
  // tile or video behind the text. Scoring those against an ancestor's colour
  // invents a failure that is not on screen, so they are skipped instead.
  const bgsOf = (el) => {
    const box = el.getBoundingClientRect();
    // A box paints only behind what it overlaps, except the root and body, which fill the canvas.
    const isBehind = (node) => {
      if (node === document.body || node === document.documentElement) return true;
      const b = node.getBoundingClientRect();
      return b.left < box.right && b.right > box.left && b.top < box.bottom && b.bottom > box.top;
    };
    const stack = [];
    let node = el;
    while (node) {
      const cls = node.className?.toString?.() ?? '';
      if (/leaflet/.test(cls)) return null;
      if (node.querySelector && node.querySelector(':scope > img, :scope > canvas, :scope > video')) return null;
      if (!isBehind(node)) {
        node = node.parentElement;
        continue;
      }
      const cs = getComputedStyle(node);
      if (cs.backgroundImage && cs.backgroundImage !== 'none') return null;
      const c = rgb(cs.backgroundColor);
      if (c && c.a > 0) {
        if (c.a === 1) return [flatten(stack, c.c)];
        stack.push(c);
      }
      if (cs.backdropFilter && cs.backdropFilter !== 'none') {
        return throughGlass(cs.backdropFilter).map((page) => flatten(stack, page));
      }
      node = node.parentElement;
    }
    return [flatten(stack, [255, 255, 255])];
  };

  const out = [];
  for (const el of document.querySelectorAll('*')) {
    const direct = [...el.childNodes].some(
      (n) => n.nodeType === 3 && n.textContent.trim().length > 1,
    );
    if (!direct) continue;
    const cs = getComputedStyle(el);
    if (cs.visibility === 'hidden' || cs.display === 'none' || +cs.opacity === 0) continue;
    const r = el.getBoundingClientRect();
    if (r.width < 2 || r.height < 2) continue;

    const fg = rgb(cs.color);
    if (!fg) continue;
    const bgs = bgsOf(el);
    if (bgs === null) continue;
    const score = Math.min(...bgs.map((bg) => ratio(fg.a === 1 ? fg.c : over(fg, bg), bg)));

    const px = parseFloat(cs.fontSize);
    const bold = +cs.fontWeight >= 700;
    const min = px >= 24 || (bold && px >= 18.66) ? 3 : 4.5;
    if (score < min) {
      out.push({
        ratio: +score.toFixed(2),
        min,
        px: Math.round(px),
        text: el.textContent.trim().replace(/\\s+/g, ' ').slice(0, 45),
        cls: (el.className?.toString?.() ?? '').slice(0, 70),
      });
    }
  }
  return out;
})()`;

const browser = await chromium.launch({
  executablePath: '/usr/bin/chromium',
  args: ['--no-sandbox', '--disable-dev-shm-usage'],
});
const ctx = await browser.newContext({ ...VIEWPORT_DEFS.desktop });
await ctx.addInitScript((t) => {
  try { localStorage.setItem('temari-theme', t); } catch { /* private mode */ }
}, theme);
const page = await ctx.newPage();
await login(page);

const pages = await discoverPageRoutes(page);
let total = 0;
for (const p of pages) {
  await page.goto(`${BASE}${p.path}`, { waitUntil: 'networkidle' }).catch(() => {});
  const rows = await page.evaluate(AUDIT);
  const seen = new Map();
  for (const r of rows) seen.set(`${r.cls}|${r.ratio}`, r);
  if (seen.size) {
    console.log(`\n## ${theme} ${p.path} — ${seen.size}`);
    for (const r of seen.values()) {
      console.log(`  ${r.ratio} (min ${r.min}, ${r.px}px) "${r.text}"  ::  ${r.cls}`);
    }
    total += seen.size;
  }
}
console.log(`\nTOTAL ${theme}: ${total}`);
await browser.close();
