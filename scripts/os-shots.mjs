// F-116 — screenshots of every /os screen plus the gallery the owner opens by double click.
//
//   docker compose run --rm screenshots node scripts/os-shots.mjs
//   BASE_URL=https://memeos.local EXTRA_HOST=... (same env as ui-smoke)
//
// For each route it stores a 1440x900 shot in reports/sprint-04/screens/ and counts the LIVE/MOCK badges
// the screen actually rendered, so the gallery cannot claim a widget is live when the panel says MOCK.
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';

const require = createRequire(import.meta.url);
const playwright = (() => {
    for (const spec of ['playwright', '/usr/lib/node_modules/playwright', '/usr/local/lib/node_modules/playwright']) {
        try {
            return require(spec);
        } catch {
            /* next */
        }
    }
    throw new Error('playwright is not installed (see docker/screenshots/Dockerfile)');
})();
const { chromium } = playwright;

const BASE = process.env.BASE_URL ?? 'http://web:8000';
const PASSWORD = process.env.MEMEOS_DEMO_PASSWORD ?? 'memeos-demo-only';
const OUT = path.resolve('reports/sprint-04/screens');

const SCREENS = [
    { path: '/os', name: 'Command Center', task: 'F-102' },
    { path: '/os/market-radar', name: 'Market Radar', task: 'F-103' },
    { path: '/os/tokens', name: 'Token Research', task: 'F-104' },
    { path: '/os/tokens/demo-1', name: 'Token dossier', task: 'F-104' },
    { path: '/os/wallets', name: 'Wallet Intelligence', task: 'F-105' },
    { path: '/os/wallets/demo-1', name: 'Wallet profile', task: 'F-105' },
    { path: '/os/fraud', name: 'Fraud Explorer', task: 'F-106' },
    { path: '/os/simulation-lab', name: 'Simulation Lab', task: 'F-107' },
    { path: '/os/budget-lab', name: 'Budget Lab', task: 'F-108' },
    { path: '/os/strategy-lab', name: 'Strategy Lab', task: 'F-109' },
    { path: '/os/analytics', name: 'Analytics & Agents', task: 'F-110' },
    { path: '/os/ai-control', name: 'AI Control Center', task: 'F-111' },
    { path: '/os/project-studio', name: 'Project Studio', task: 'F-112' },
    { path: '/os/operations', name: 'Operations & Security', task: 'F-113' },
    { path: '/os/progress', name: 'Scope & Progress', task: 'F-114' },
    { path: '/os/kit', name: 'Component kit', task: 'F-101' },
];

async function main() {
    await mkdir(OUT, { recursive: true });
    const browser = await chromium.launch();
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true });
    const page = await ctx.newPage();

    // Sprint 04 (F-204): the gallery is shot as the administrator, one click in, like the owner.
    await page.goto(`${BASE}/`, { waitUntil: 'load' });
    await Promise.all([
        page.waitForURL(/\/os/),
        page.locator('[data-demo-role="administrator"]').click(),
    ]);
    console.log('  signed in as administrator@memeos.local (one click)');

    const rows = [];
    for (const s of SCREENS) {
        const errors = [];
        let forbidden = 0;
        const onConsole = (m) => {
            if (m.type() === 'error') errors.push(m.text());
        };
        const onResponse = (r) => {
            if (r.status() === 403) forbidden += 1;
        };
        page.on('console', onConsole);
        page.on('response', onResponse);
        await page.goto(`${BASE}${s.path}`, { waitUntil: 'networkidle' });
        await page.waitForTimeout(600);

        const counts = await page.evaluate(() => {
            const sources = Array.from(document.querySelectorAll('section[data-source]')).map(
                (n) => n.getAttribute('data-source') ?? 'none',
            );
            return {
                live: sources.filter((v) => v === 'live').length,
                mock: sources.filter((v) => v === 'mock').length,
                partial: sources.filter((v) => v === 'partial').length,
                // A panel the signed-in role may not read is a third state, not a mock (F-204).
                denied: sources.filter((v) => v === 'none').length,
                panels: sources.length,
            };
        });

        // A resource the analyst role may not read answers 403 and the browser logs it; that is a
        // designed state (Panel shows its "no access" state), not a broken screen.
        if (forbidden > 0) {
            const kept = errors.filter((e) => !/Failed to load resource/.test(e));
            errors.length = 0;
            errors.push(...kept);
        }

        const file = `${s.path === '/os' ? 'os' : s.path.replace(/^\/os\//, '').replace(/\//g, '-')}.png`;
        await page.screenshot({ path: path.join(OUT, file), fullPage: true });
        page.off('console', onConsole);
        page.off('response', onResponse);
        rows.push({ ...s, file, ...counts, errors });
        console.log(
            `shot ${s.path} -> ${file} (panels ${counts.panels}: live ${counts.live}, mock ${counts.mock}, denied ${counts.denied}), console errors: ${errors.length}`,
        );
    }

    await browser.close();

    const cards = rows
        .map(
            (r) => `    <figure>
      <img src="screens/${r.file}" alt="${r.name}">
      <figcaption><b>${r.name}</b> <code>${r.path}</code><span class="meta">${r.task} · ${r.panels} panels · <span class="live">${r.live} live</span> · <span class="mock">${r.mock} mock</span>${r.denied ? ` · <span class="denied">${r.denied} denied for this role</span>` : ''}${r.errors.length ? ` · <span class="err">${r.errors.length} console errors</span>` : ''}</span></figcaption>
    </figure>`,
        )
        .join('\n');

    const html = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>MEME OS — Sprint 04 screens</title>
<style>
  :root { color-scheme: dark; }
  body { margin: 0; background: #070a0f; color: #e2e8f0; font: 14px/1.5 ui-sans-serif, system-ui, sans-serif; }
  header { padding: 28px 32px 8px; }
  h1 { margin: 0; font-size: 21px; font-weight: 600; }
  p { margin: 6px 0 0; color: #94a3b8; font-size: 13px; }
  main { display: grid; gap: 24px; padding: 20px 32px 48px; grid-template-columns: repeat(auto-fill, minmax(560px, 1fr)); }
  figure { margin: 0; border: 1px solid #1e293b; border-radius: 10px; overflow: hidden; background: #0e131c; }
  img { display: block; width: 100%; height: auto; border-bottom: 1px solid #1e293b; }
  figcaption { padding: 10px 12px; font-size: 12.5px; }
  code { color: #8b6cff; }
  .meta { display: block; margin-top: 3px; color: #64748b; font-size: 11.5px; }
  .live { color: #34d399; } .mock { color: #94a3b8; } .denied { color: #fbbf24; } .err { color: #fb7185; }
</style></head>
<body>
  <header>
    <h1>MEME OS — Sprint 04 visual check</h1>
    <p>${rows.length} screens, 1440×900, generated from the running app by <code>scripts/os-shots.mjs</code>.
       Badges come from the resource meta the server sent, not from a client switch.</p>
  </header>
  <main>
${cards}
  </main>
</body></html>
`;

    await writeFile(path.resolve('reports/sprint-04/gallery.html'), html, 'utf8');
    console.log(`gallery: reports/sprint-04/gallery.html (${rows.length} screens)`);

    // F-204: the caption must match the registry, checked by the script and not by eye.
    const registry = JSON.parse(await readFile('contracts/ui/v1/resources.json', 'utf8'));
    const mismatches = [];
    for (const r of rows) {
        const key = r.path === '/os' ? 'dashboard' : r.path.replace(/^\/os\//, '');
        const section = (registry.sections ?? []).find((s) => s.key === key);
        if (!section) continue; // detail pages (token dossier, wallet profile) have no section
        const expected = { panels: 0, live: 0, mock: 0 };
        for (const w of section.widgets ?? []) {
            const status = registry.resources[w.resource]?.status ?? 'mock';
            expected.panels += 1;
            if (status === 'live') expected.live += 1;
            else expected.mock += 1;
        }
        const rendered = r.panels - r.denied;
        if (rendered !== expected.panels || (r.denied === 0 && (r.live !== expected.live || r.mock !== expected.mock))) {
            mismatches.push(`${r.path}: rendered ${rendered} (${r.live} live / ${r.mock} mock / ${r.denied} denied), registry ${expected.panels} (${expected.live} live / ${expected.mock} mock)`);
        }
    }
    if (mismatches.length > 0) {
        for (const m of mismatches) console.error(`gallery mismatch: ${m}`);
        process.exitCode = 1;
    }

    const bad = rows.filter((r) => r.errors.length > 0);
    if (bad.length > 0) {
        console.error('console errors on:', bad.map((b) => b.path).join(', '));
        process.exitCode = 1;
    }
}

main().catch((e) => {
    console.error(e);
    process.exit(1);
});
