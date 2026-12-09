// Task F-030: `make ui-smoke` — is the screen really rendered?
//
// Two passes are possible, and both must be green:
//   node scripts/ui-smoke.mjs --base http://web:8000        --label internal --out reports/sprint-02/screens/internal
//   node scripts/ui-smoke.mjs --base https://memeos.local   --label edge     --out reports/sprint-02/screens/edge
//
// A page fails when: a console error or pageerror appears; a request fails or answers >= 400 from our own
// origin; #app is empty; the number of widgets or of MOCK/LIVE badges differs from the UI registry
// (contracts/ui/v1/resources.json). A 200 response alone proves nothing (lead review Z-1).
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';

const require = createRequire(import.meta.url);
const playwright = (() => {
    for (const spec of ['playwright', '/usr/lib/node_modules/playwright', '/usr/local/lib/node_modules/playwright']) {
        try {
            return require(spec);
        } catch {
            /* try the next location */
        }
    }
    throw new Error('playwright is not installed (see docker/screenshots/Dockerfile)');
})();
const { chromium } = playwright;

function arg(name, fallback) {
    const i = process.argv.indexOf(`--${name}`);
    return i >= 0 && process.argv[i + 1] ? process.argv[i + 1] : fallback;
}

const BASE = arg('base', process.env.BASE_URL ?? 'http://web:8000').replace(/\/$/, '');
const LABEL = arg('label', 'internal');
const OUT = path.resolve(arg('out', `reports/sprint-02/screens/${LABEL}`));
const PASSWORD = process.env.MEMEOS_DEMO_PASSWORD ?? 'memeos-demo-only';
const IGNORE_HTTPS_ERRORS = process.env.IGNORE_HTTPS_ERRORS === '1';

const registry = JSON.parse(await readFile('contracts/ui/v1/resources.json', 'utf8'));
const origin = new URL(BASE).origin;

// Expected widgets and badge split per section, straight from the registry.
const expected = new Map();
for (const section of registry.sections) {
    const widgets = section.widgets ?? [];
    const mock = widgets.filter((w) => (registry.resources[w.resource]?.status ?? 'mock') !== 'live').length;
    expected.set(section.key, { widgets: widgets.length, mock, live: widgets.length - mock });
}

const failures = [];
const pages = [];
const pad = (n) => String(n).padStart(2, '0');

function fail(where, message) {
    failures.push(`${where}: ${message}`);
    console.log(`  FAIL ${where}: ${message}`);
}

async function check(page, url, key, expectedCounts, file) {
    const consoleErrors = [];
    const pageErrors = [];
    const badRequests = [];
    const forbidden = [];
    const aborted = [];

    const onConsole = (msg) => {
        if (msg.type() !== 'error') return;
        const text = msg.text();
        // The dev-font CDN is external and may be unreachable in a sandbox; it is not our origin.
        if (IGNORE_HTTPS_ERRORS && /fonts\.bunny\.net/.test(text)) return;
        consoleErrors.push(text);
    };
    const onPageError = (err) => pageErrors.push(String(err && err.message ? err.message : err));
    const onRequestFailed = (req) => {
        if (!req.url().startsWith(origin)) return;
        if (IGNORE_HTTPS_ERRORS && /fonts\.bunny\.net/.test(req.url())) return;
        const errorText = req.failure()?.errorText ?? 'unknown';
        // ERR_ABORTED means the page cancelled a request it no longer needs (route change, unmount).
        // It is not a broken screen; the widget state itself is checked below.
        if (errorText.includes('ERR_ABORTED')) {
            aborted.push(req.url());
            return;
        }
        badRequests.push(`failed ${req.method()} ${req.url()} (${errorText})`);
    };
    const onResponse = (res) => {
        if (!res.url().startsWith(origin)) return;
        // 403 is a real answer, not a broken screen: the widget renders "немає доступу" for a role that
        // may not read the resource (rule L point 5). The denied state is checked separately below.
        if (res.status() === 403) {
            forbidden.push(res.url());
            return;
        }
        if (res.status() >= 400) badRequests.push(`${res.status()} ${res.request().method()} ${res.url()}`);
    };

    page.on('console', onConsole);
    page.on('pageerror', onPageError);
    page.on('requestfailed', onRequestFailed);
    page.on('response', onResponse);

    const response = await page.goto(url, { waitUntil: 'networkidle', timeout: 30000 });
    await page.waitForTimeout(700); // let the widgets finish their own /api/v1 calls

    const status = response ? response.status() : 0;
    if (status !== 200) fail(key, `navigation status ${status}`);

    const appChildren = await page.locator('#app > *').count();
    if (appChildren === 0) fail(key, '#app is empty (blank screen)');

    // Sprint 03 (F-100/F-102): `dashboard` is a bespoke Command Center built from kit/ panels, so the
    // registry's generic widget count no longer describes it. Its contract is: panels render, each one
    // shows its own MOCK/LIVE badge, and nothing errors. Other sections keep the registry comparison.
    if (key === 'dashboard') {
        const panels = await page.locator('section header h3').count();
        const badges = await page.locator('section header span[title]').count();
        if (panels === 0) fail(key, 'no panels rendered on the Command Center');
        if (badges === 0) fail(key, 'no resource badges on the Command Center (every panel must show its source)');
    }

    const widgets = await page.locator('section.mo-w').count();
    // The badge carries the source as a CSS class (mock/live) and shows it in upper case.
    const mockBadges = await page.locator('section.mo-w .mo-badge.mock').count();
    const liveBadges = await page.locator('section.mo-w .mo-badge.live').count();

    if (expectedCounts && key !== 'dashboard') {
        if (widgets !== expectedCounts.widgets) {
            fail(key, `widgets ${widgets}, registry says ${expectedCounts.widgets}`);
        }
        if (mockBadges + liveBadges !== expectedCounts.widgets) {
            fail(key, `badges ${mockBadges + liveBadges} (MOCK ${mockBadges} + LIVE ${liveBadges}), registry says ${expectedCounts.widgets}`);
        }
    }

    const unexpectedConsole = consoleErrors.filter(
        (message) => !(forbidden.length > 0 && /Failed to load resource/.test(message)),
    );
    for (const message of unexpectedConsole) fail(key, `console error: ${message}`);
    for (const message of pageErrors) fail(key, `page error: ${message}`);
    for (const message of badRequests) fail(key, message);
    if (forbidden.length > 0) {
        const denied = await page.locator('section.mo-w .mo-state.denied').count();
        if (denied === 0) fail(key, `${forbidden.length} forbidden response(s) but no "немає доступу" state on screen`);
    }

    if (file) {
        await page.screenshot({ path: file, fullPage: true });
    }

    page.off('console', onConsole);
    page.off('pageerror', onPageError);
    page.off('requestfailed', onRequestFailed);
    page.off('response', onResponse);

    const record = { key, url, status, widgets, mockBadges, liveBadges, appChildren, console: unexpectedConsole.length, pageErrors: pageErrors.length, badRequests: badRequests.length, forbidden: forbidden.length, aborted: aborted.length };
    pages.push(record);
    console.log(`  ${status} ${key.padEnd(16)} widgets=${widgets} mock=${mockBadges} live=${liveBadges} console=${consoleErrors.length} badRequests=${badRequests.length}`);
}

await mkdir(OUT, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true });

console.log(`[ui-smoke ${LABEL}] base ${BASE}`);
await page.goto(`${BASE}/login`, { waitUntil: 'networkidle', timeout: 30000 });
await page.fill('#email', 'analyst@memeos.local');
await page.fill('#password', PASSWORD);
await Promise.all([
    page.waitForURL(/\/os/, { timeout: 30000 }),
    page.click('button[type=submit]'),
]);
console.log('  logged in as analyst@memeos.local');

const sections = registry.sections.map((s) => s.key);
let i = 1;
for (const key of sections) {
    const url = key === 'dashboard' ? `${BASE}/os` : `${BASE}/os/${key}`;
    await check(page, url, key, expected.get(key), path.join(OUT, `${pad(i)}-${key}.png`));
    i++;
}
await check(page, `${BASE}/os/progress`, 'progress', null, path.join(OUT, `${pad(i)}-progress.png`));

await browser.close();

const summary = {
    label: LABEL,
    base: BASE,
    pages,
    failures,
    result: failures.length === 0 ? 'OK' : 'FAIL',
};
await writeFile(path.join(OUT, 'ui-smoke.json'), JSON.stringify(summary, null, 2));

console.log(`[ui-smoke ${LABEL}] ${summary.result}: ${pages.length} pages, ${failures.length} problem(s)`);
process.exit(failures.length === 0 ? 0 : 1);
