#!/usr/bin/env node
/*
 * Accessibility sweep (EA-6, A-03). Seeds a throwaway SQLite app, serves it, signs the seeded person in through the
 * local-only /_a11y/sign-in route, and runs axe-core (WCAG 2.2 A and AA) on the main pages at 1440 and 390 px, in the
 * dark and the light theme. Exits 1 on any serious or critical violation.
 *
 *   npm run a11y                       public and signed-in pages
 *   npm run a11y -- --public           public pages only
 *   npm run a11y -- --shots docs/x     also save a screenshot of every page and state (add --widths 1440,768,390)
 *   npm run a11y -- --only runs,social pages whose name contains one of the words
 *
 * Needs: php with pdo_sqlite, a built public/build (npm run build), and `npx playwright install chromium` once.
 * It never touches .env: everything is passed in the environment, and production is refused by the app itself.
 */
import { spawn, spawnSync } from 'node:child_process';
import { mkdirSync, rmSync, writeFileSync, existsSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { AxeBuilder } from '@axe-core/playwright';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const args = process.argv.slice(2);
const flag = (name) => args.includes(`--${name}`);
const option = (name, fallback) => { const i = args.indexOf(`--${name}`); return i >= 0 ? args[i + 1] : fallback; };

const port = Number(option('port', 8187));
const base = `http://127.0.0.1:${port}`;
const shots = option('shots', null);
const only = option('only', null);
const widths = option('widths', '1440,390').split(',').map(Number);
const themes = ['dark', 'light'];
const work = join(root, 'storage/a11y');
const database = join(work, 'sweep.sqlite');

const env = {
    ...process.env,
    APP_ENV: 'local', APP_DEBUG: 'true', APP_URL: base,
    APP_KEY: process.env.APP_KEY || 'base64:' + Buffer.alloc(32, 7).toString('base64'),
    DB_CONNECTION: 'sqlite', DB_DATABASE: database, DB_URL: '',
    SESSION_DRIVER: 'file', SESSION_SECURE_COOKIE: 'false', SESSION_ENCRYPT: 'false',
    CACHE_STORE: 'file', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array', BROADCAST_CONNECTION: 'log',
    LOG_CHANNEL: 'single', AI_PROVIDER: 'mock', SENTRY_LARAVEL_DSN: '', TELESCOPE_ENABLED: 'false',
    A11Y_SIGN_IN: 'true', A11Y_EMAIL: 'a11y@example.test',
};

const PUBLIC = [
    ['landing', '/'],
    ['terms', '/terms'],
    ['policy', '/policy'],
];

const SIGNED_IN = [
    ['dashboard', '/dashboard'],
    ['agents', '/my-agents'],
    ['agent detail', { from: '/my-agents', link: 'a.row-main[href*="/my-agents/"]' }],
    ['agent setup', { from: '/my-agents', link: 'a.row-main[href*="/my-agents/"]', suffix: '/setup' }],
    ['new agent', '/my-agents/new'],
    ['teams', '/my-agents/teams'],
    ['runs', '/runs'],
    ['run detail', { from: '/runs', link: 'a.row[href*="/runs/"]' }],
    ['approvals', '/governance/approvals'],
    ['decisions', '/governance/decisions'],
    ['audit', '/governance/audit'],
    ['workflows', '/workflows'],
    ['workflow builder', { from: '/workflows', link: 'a[href$="/builder"]' }],
    ['knowledge', '/organization/knowledge'],
    ['memory', '/organization/memory'],
    ['custom tools', '/organization/skills'],
    ['members', '/organization/members'],
    ['usage', '/usage'],
    ['settings', '/organization/settings'],
    ['security', '/security'],
    ['billing', '/billing'],
    ['templates', '/marketplace'],
    ['social', '/social'],
    ['social inbox', '/social/inbox'],
    ['social leads', '/social/leads'],
    ['social posts', '/social/posts'],
    ['social sentiment', '/social/sentiment'],
    ['social accounts', '/social/accounts'],
    ['social connect', '/social/connect'],
    ['account', '/user/profile'],
    ['notifications open', { at: '/dashboard', click: 'button.dh-bell' }],
];

function artisan(...command) {
    const result = spawnSync('php', ['artisan', ...command], { cwd: root, env, encoding: 'utf8' });
    if (result.status !== 0) {
        throw new Error(`php artisan ${command.join(' ')} failed:\n${result.stdout}\n${result.stderr}`);
    }
}

async function serve() {
    const server = spawn('php', ['-S', `127.0.0.1:${port}`, join(root, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], { cwd: join(root, 'public'), env, stdio: 'ignore' });
    for (let i = 0; i < 60; i++) {
        try { if ((await fetch(`${base}/up`)).status < 500) return server; } catch { /* not up yet */ }
        await new Promise((r) => setTimeout(r, 250));
    }
    server.kill();
    throw new Error(`The app did not answer on ${base}`);
}

// 'load' plus a short settle: Livewire pages that poll never reach a long network silence.
async function open(page, url) {
    const response = await page.goto(base + url, { waitUntil: 'load' });
    await page.waitForLoadState('networkidle', { timeout: 2500 }).catch(() => {});
    return response;
}

async function resolveTarget(page, target) {
    if (typeof target === 'string') return { url: target };
    if (target.at) return { url: target.at, click: target.click };
    await open(page, target.from);
    const href = await page.locator(target.link).first().getAttribute('href');
    if (!href) throw new Error(`No link ${target.link} on ${target.from}`);
    return { url: href.replace(base, '') + (target.suffix ?? '') };
}

async function sweep(browser, pages, signedIn) {
    const results = [];
    for (const width of widths) {
        for (const theme of themes) {
            const context = await browser.newContext({ viewport: { width, height: width < 600 ? 844 : 900 }, colorScheme: theme, reducedMotion: 'reduce' });
            await context.addInitScript((t) => { try { localStorage.setItem('dot-agents-theme', t); } catch { /* storage off */ } }, theme);
            const page = await context.newPage();
            page.setDefaultTimeout(15000);
            if (signedIn) {
                await open(page, '/_a11y/sign-in?to=/dashboard');
                if (!page.url().includes('/dashboard')) throw new Error(`Sign-in landed on ${page.url()}`);
            }
            for (const [name, target] of pages) {
                if (only && !only.split(',').some((word) => name.includes(word))) continue;
                const label = `${name} @${width} ${theme}`;
                try {
                    const { url, click } = await resolveTarget(page, target);
                    const response = await open(page, url);
                    if (!response || response.status() >= 400) throw new Error(`HTTP ${response?.status()} for ${url}`);
                    if (!(await page.locator('html[lang]').count())) throw new Error(`${url} did not render the app (${page.url()})`);
                    if (click) { await page.locator(click).first().click(); await page.waitForTimeout(250); }
                    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
                    const violations = axe.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.map((n) => ({ target: n.target.join(' '), summary: n.failureSummary })) }));
                    // Not an axe rule, but the rendered pass needs it: a page wider than the viewport scrolls sideways.
                    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
                    if (overflow > 1) console.log(`WIDE ${label}  ${overflow}px wider than the viewport`);
                    results.push({ label, url, violations, overflow });
                    if (shots) {
                        mkdirSync(shots, { recursive: true });
                        await page.screenshot({ path: join(shots, `${name.replaceAll(' ', '-')}-${width}-${theme}.png`), fullPage: true });
                    }
                    const bad = violations.filter((v) => v.impact === 'serious' || v.impact === 'critical');
                    console.log(`${bad.length ? 'FAIL' : 'ok  '} ${label}${violations.length ? `  (${violations.map((v) => `${v.id}:${v.impact} ${v.nodes[0]?.target ?? ''}`).join(', ')})` : ''}`);
                } catch (error) {
                    results.push({ label, url: String(target.from ?? target.at ?? target), error: String(error.message ?? error) });
                    console.log(`ERR  ${label}  ${error.message ?? error}`);
                }
            }
            await context.close();
        }
    }
    return results;
}

rmSync(work, { recursive: true, force: true });
mkdirSync(work, { recursive: true });
writeFileSync(database, '');
if (!existsSync(join(root, 'public/build/manifest.json'))) throw new Error('Run npm run build first.');

// Refuse to go on unless the app really sees the throwaway SQLite file as a local app: migrate:fresh empties its database.
const about = JSON.parse(spawnSync('php', ['artisan', 'about', '--only=environment,drivers', '--json'], { cwd: root, env, encoding: 'utf8' }).stdout || '{}');
if (about.environment?.environment !== 'local' || about.drivers?.database !== 'sqlite') {
    throw new Error(`Refusing to seed: the app reports ${JSON.stringify(about.environment?.environment)} on ${JSON.stringify(about.drivers?.database)}.`);
}

artisan('migrate:fresh', '--force', '--quiet');
artisan('db:seed', '--class=A11ySweepSeeder', '--force', '--quiet');

const server = await serve();
const browser = await chromium.launch();
let results = [];
try {
    results = await sweep(browser, PUBLIC, false);
    if (!flag('public')) results = results.concat(await sweep(browser, SIGNED_IN, true));
} finally {
    await browser.close();
    server.kill();
}

writeFileSync(join(work, 'report.json'), JSON.stringify(results, null, 2));
const serious = results.flatMap((r) => (r.violations ?? []).filter((v) => v.impact === 'serious' || v.impact === 'critical').map((v) => ({ ...v, label: r.label })));
const errors = results.filter((r) => r.error);
const all = results.flatMap((r) => r.violations ?? []);
console.log(`\n${results.length} page states swept: ${serious.length} serious or critical, ${all.length - serious.length} moderate or minor, ${errors.length} errors. Report: storage/a11y/report.json`);
for (const v of serious) console.log(`  ${v.label}: ${v.id} (${v.impact}) ${v.help}\n    ${v.nodes.slice(0, 3).map((n) => n.target).join('\n    ')}`);
process.exit(serious.length || errors.length ? 1 : 0);
