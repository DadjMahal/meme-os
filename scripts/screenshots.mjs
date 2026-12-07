// Task F-003 (real shell) + F-009 (static ui-preview): screenshots with headless Chromium.
//
//   node scripts/screenshots.mjs            # 12 sections + Build progress of the real app, then the preview
//
// Every shot is 1440x900, full page. The app run logs in as the demo analyst (MEMEOS_DEMO_PASSWORD).
// Files: reports/sprint-01/screens/<nn>-<section>.png and reports/sprint-01/screens/preview/<nn>-<section>.png
import { mkdir } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';

// Playwright is installed globally in docker/screenshots/Dockerfile (npm root -g = /usr/lib/node_modules).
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

const BASE = process.env.BASE_URL ?? 'http://web:8000';
const PASSWORD = process.env.MEMEOS_DEMO_PASSWORD ?? 'memeos-demo-only';
const OUT = path.resolve('reports/sprint-01/screens');
const SECTIONS = [
    'dashboard',
    'market-radar',
    'wallets',
    'tokens',
    'fraud',
    'simulation-lab',
    'budget-lab',
    'strategy-lab',
    'ai-control',
    'analytics',
    'project-studio',
    'operations',
];
const pad = (n) => String(n).padStart(2, '0');

async function shoot(page, url, file) {
    await page.goto(url, { waitUntil: 'networkidle' });
    await page.waitForTimeout(600); // let the widgets finish their own /api/v1 calls
    await page.screenshot({ path: file, fullPage: true });
    console.log(`  ${path.relative(process.cwd(), file)}`);
}

async function appShots() {
    const browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });

    await page.goto(`${BASE}/login`, { waitUntil: 'networkidle' });
    await page.fill('#email', 'analyst@memeos.local');
    await page.fill('#password', PASSWORD);
    await Promise.all([page.waitForURL(/\/os/, { timeout: 20000 }), page.click('button[type=submit]')]);
    console.log('logged in as analyst@memeos.local');

    let i = 1;
    for (const key of SECTIONS) {
        const url = key === 'dashboard' ? `${BASE}/os` : `${BASE}/os/${key}`;
        await shoot(page, url, path.join(OUT, `${pad(i)}-${key}.png`));
        i++;
    }
    await shoot(page, `${BASE}/os/progress`, path.join(OUT, `${pad(i)}-progress.png`));

    await browser.close();
    return i;
}

async function previewShots() {
    const dir = path.join(OUT, 'preview');
    const browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    const fileUrl = 'file://' + path.resolve('ui-preview/index.html');

    let i = 1;
    for (const key of SECTIONS) {
        await page.goto(`${fileUrl}#${key}`, { waitUntil: 'load' });
        const target = page.locator(`#${key}`);
        if (await target.count()) {
            await target.screenshot({ path: path.join(dir, `${pad(i)}-${key}.png`) });
        } else {
            await page.screenshot({ path: path.join(dir, `${pad(i)}-${key}.png`), fullPage: true });
        }
        console.log(`  ${path.relative(process.cwd(), path.join(dir, `${pad(i)}-${key}.png`))}`);
        i++;
    }
    await page.goto(`${fileUrl}#progress`, { waitUntil: 'load' });
    await page.locator('#progress').screenshot({ path: path.join(dir, `${pad(i)}-progress.png`) });
    console.log(`  ${path.relative(process.cwd(), path.join(dir, `${pad(i)}-progress.png`))}`);

    await browser.close();
}

await mkdir(OUT, { recursive: true });
await mkdir(path.join(OUT, 'preview'), { recursive: true });

console.log(`real shell -> ${BASE}`);
await appShots();
console.log('static preview -> ui-preview/index.html');
await previewShots();
console.log('screenshots done');
