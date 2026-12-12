// Temporary: F-200/F-201 snapshots (login screen, sidebar and user menu). Deleted after the shots.
import { createRequire } from 'node:module';
import { mkdir } from 'node:fs/promises';

const require = createRequire(import.meta.url);
const playwright = (() => {
    for (const spec of ['playwright', '/usr/lib/node_modules/playwright', '/usr/local/lib/node_modules/playwright']) {
        try {
            return require(spec);
        } catch {
            /* next */
        }
    }
    throw new Error('playwright not installed');
})();

const BASE = process.env.BASE_URL ?? 'http://web:8000';
const PASSWORD = process.env.MEMEOS_DEMO_PASSWORD ?? 'memeos-demo-only';
const OUT = 'reports/sprint-04/screens';
await mkdir(OUT, { recursive: true });

const browser = await playwright.chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
const errors = [];
page.on('console', (m) => {
    if (m.type() === 'error') errors.push(m.text());
});

await page.goto(`${BASE}/login`, { waitUntil: 'networkidle' });
await page.waitForTimeout(500);
const buttons = await page.$$eval('[data-demo-role]', (n) => n.length);
await page.screenshot({ path: `${OUT}/login.png`, fullPage: true });
console.log(`login: ${buttons} demo buttons, console errors ${errors.length}, title: ${await page.title()}`);

await page.fill('input[type=email]', 'administrator@memeos.local');
await page.fill('input[type=password]', PASSWORD);
await page.click('button[type=submit]');
await page.waitForURL('**/os', { timeout: 20000 });

await page.goto(`${BASE}/settings/profile`, { waitUntil: 'networkidle' });
await page.waitForTimeout(400);
await page.screenshot({ path: `${OUT}/sidebar-user-menu.png`, fullPage: true });
console.log(`settings: console errors so far ${errors.length}`);
await browser.close();
