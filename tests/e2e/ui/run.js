// UI on many devices: screenshots + automatic layout checks + admin checkbox
// persistence. Writes .runtime/results/ui.json and screenshots/<device>/<page>.png.
//
//   node ui/run.js [--device iphone-se] [--page settings] [--no-checkboxes]
const fs = require('fs');
const path = require('path');
const { chromium, webkit, devices } = require('playwright');
const { PAGES, ADMIN_CHECKBOX_PAGES } = require('./pages');
const { pageChecks, expandForScreenshot } = require('./checks');
const { routeExternal } = require('./cdn');

const E2E = path.resolve(__dirname, '..');
const RT = path.join(E2E, '.runtime');
const SHOTS = path.join(E2E, 'screenshots');
const BASE = process.env.E2E_PANEL_URL || 'http://127.0.0.1:8080';
const seed = JSON.parse(fs.readFileSync(path.join(RT, 'seed.json'), 'utf8'));

const arg = (name) => {
    const i = process.argv.indexOf(`--${name}`);
    return i > -1 ? process.argv[i + 1] : null;
};

const DEVICES = [
    { name: 'iphone-se', descriptor: devices['iPhone SE'], mobile: true, wantWebkit: true },
    { name: 'iphone-15-pro', descriptor: devices['iPhone 15 Pro'], mobile: true, wantWebkit: true },
    { name: 'pixel-7', descriptor: devices['Pixel 7'], mobile: true },
    { name: 'ipad-mini', descriptor: devices['iPad Mini'], mobile: true },
    { name: 'laptop', descriptor: { viewport: { width: 1366, height: 768 } }, mobile: false },
    { name: 'desktop', descriptor: { viewport: { width: 1920, height: 1080 } }, mobile: false },
    { name: 'ultrawide', descriptor: { viewport: { width: 2560, height: 1080 } }, mobile: false },
];

function webkitAvailable() {
    try {
        return fs.existsSync(webkit.executablePath());
    } catch {
        return false;
    }
}

async function login(browser, username) {
    const context = await browser.newContext({ viewport: { width: 1366, height: 768 } });
    await routeExternal(context, BASE, new Set());
    const page = await context.newPage();
    await page.goto(`${BASE}/auth/login`);
    await page.fill('input[name=user]', username);
    await page.fill('input[name=password]', seed.password);
    await Promise.all([page.waitForURL((url) => !url.pathname.startsWith('/auth/login'), { timeout: 20000 }), page.click('button[type=submit]')]);
    const state = await context.storageState();
    await context.close();
    return state;
}

async function main() {
    const onlyDevice = arg('device');
    const onlyPage = arg('page');
    const hasWebkit = webkitAvailable();
    const chrome = await chromium.launch();
    const safari = hasWebkit ? await webkit.launch() : null;

    const states = { player: await login(chrome, 'player'), admin: await login(chrome, 'admin'), anon: { cookies: [], origins: [] } };
    const stubbed = new Set();
    const results = { started: new Date().toISOString(), base: BASE, webkit: hasWebkit, pages: [], checkboxes: [] };

    for (const device of DEVICES) {
        if (onlyDevice && device.name !== onlyDevice) continue;
        const useWebkit = device.wantWebkit && safari;
        const browser = useWebkit ? safari : chrome;
        const engine = useWebkit ? 'webkit' : 'chromium';
        for (const spec of PAGES(seed)) {
            if (onlyPage && spec.name !== onlyPage) continue;
            const { defaultBrowserType, ...descriptor } = device.descriptor;
            const context = await browser.newContext({ ...descriptor, storageState: states[spec.as] });
            await routeExternal(context, BASE, stubbed);
            const page = await context.newPage();
            const consoleErrors = [];
            const origin = new URL(BASE).origin;
            page.on('requestfailed', (req) => {
                if (new URL(req.url()).origin === origin) consoleErrors.push(`request failed: ${req.url()} ${req.failure()?.errorText}`);
            });
            page.on('response', (res) => {
                if (new URL(res.url()).origin === origin && res.status() >= 500) consoleErrors.push(`HTTP ${res.status()}: ${res.url()}`);
            });
            page.on('console', (msg) => msg.type() === 'error' && consoleErrors.push(msg.text().slice(0, 300)));
            page.on('pageerror', (err) => consoleErrors.push(`pageerror: ${String(err.message).slice(0, 300)}`));
            const entry = { device: device.name, engine, page: spec.name, url: spec.url, checks: {} };
            try {
                const response = await page.goto(BASE + spec.url, { waitUntil: 'networkidle', timeout: 45000 });
                entry.status = response ? response.status() : null;
                if (spec.prepare) await spec.prepare(page);
                await page.waitForTimeout(spec.settle ?? 600);
                Object.assign(entry.checks, await pageChecks(page, { mobile: device.mobile, ignore: spec.ignore || {} }));
                const dir = path.join(SHOTS, device.name);
                fs.mkdirSync(dir, { recursive: true });
                await expandForScreenshot(page);
                await page.screenshot({ path: path.join(dir, `${spec.name}.png`), fullPage: true });
                if (spec.expect) {
                    const missing = [];
                    for (const text of spec.expect) {
                        if ((await page.getByText(text, { exact: false }).count()) === 0) missing.push(text);
                    }
                    entry.checks.content = { pass: missing.length === 0, details: missing.map((t) => `missing text: ${t}`) };
                }
            } catch (error) {
                entry.checks.load = { pass: false, details: [String(error.message).split('\n')[0]] };
            }
            const ignoredConsole = spec.ignore?.console || [];
            const errors = consoleErrors.filter((e) => !ignoredConsole.some((re) => re.test(e)));
            entry.checks.console = { pass: errors.length === 0, details: errors };
            if (entry.status && entry.status >= 400) entry.checks.load = { pass: false, details: [`HTTP ${entry.status}`] };
            results.pages.push(entry);
            const failed = Object.entries(entry.checks).filter(([, c]) => !c.pass).map(([k]) => k);
            console.log(`${failed.length ? 'FAIL' : 'ok  '} ${device.name.padEnd(14)} ${spec.name.padEnd(20)} ${failed.join(', ')}`);
            await context.close();
        }
    }

    if (!process.argv.includes('--no-checkboxes')) {
        for (const device of DEVICES.filter((d) => ['desktop', 'iphone-se'].includes(d.name))) {
            if (onlyDevice && device.name !== onlyDevice) continue;
            const useWebkit = device.wantWebkit && safari;
            const { defaultBrowserType, ...descriptor } = device.descriptor;
            const context = await (useWebkit ? safari : chrome).newContext({ ...descriptor, storageState: states.admin });
            await routeExternal(context, BASE, stubbed);
            const page = await context.newPage();
            for (const spec of ADMIN_CHECKBOX_PAGES) {
                if (onlyPage && ![spec.name, `admin-${spec.name}`].includes(onlyPage)) continue;
                const result = await checkboxRoundTrip(page, spec, device.name);
                results.checkboxes.push(result);
                console.log(`${result.pass ? 'ok  ' : 'FAIL'} ${device.name.padEnd(14)} checkboxes ${spec.name.padEnd(14)} ${result.details.slice(0, 3).join('; ')}`);
            }
            await context.close();
        }
    }

    results.stubbedExternal = [...stubbed];
    results.finished = new Date().toISOString();
    fs.mkdirSync(path.join(RT, 'results'), { recursive: true });
    // A partial run (--device / --page) replaces only its own entries.
    const file = path.join(RT, 'results', 'ui.json');
    if ((arg('device') || arg('page')) && fs.existsSync(file)) {
        const old = JSON.parse(fs.readFileSync(file, 'utf8'));
        const same = (a, b) => a.device === b.device && a.page === b.page;
        for (const kind of ['pages', 'checkboxes']) {
            results[kind] = [...old[kind].filter((o) => !results[kind].some((n) => same(o, n))), ...results[kind]];
        }
    }
    fs.writeFileSync(file, JSON.stringify(results, null, 2));
    await chrome.close();
    if (safari) await safari.close();
    const bad = results.pages.filter((p) => Object.values(p.checks).some((c) => !c.pass)).length + results.checkboxes.filter((c) => !c.pass).length;
    console.log(`\n${results.pages.length} page/device runs, ${results.checkboxes.length} checkbox runs, ${bad} with failures`);
    process.exitCode = bad ? 1 : 0;
}

/**
 * Click every checkbox in each form: the tick must visibly change; after
 * Save + reload the new state must stick. Then put everything back.
 */
async function checkboxRoundTrip(page, spec, deviceName) {
    const details = [];
    const url = BASE + spec.url;
    await page.goto(url, { waitUntil: 'networkidle' });
    const boxes = await page.$$eval('form input[type=checkbox]', (inputs) =>
        inputs.map((input, index) => {
            const label = input.id ? document.querySelector(`label[for="${CSS.escape(input.id)}"]`) : null;
            const shown = (el) => !!el && el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden';
            return {
            index,
            id: input.id || null,
            name: input.name,
            checked: input.checked,
            form: [...document.forms].indexOf(input.form),
            hasLabel: !!label,
            visible: shown(label) || shown(input),
        };
        }),
    );
    // Hidden ones (e.g. plan pickers shown only for "some plans") aren't clickable.
    const togglable = boxes.filter((b) => b.visible && !(spec.skip || []).includes(b.name));
    if (togglable.length === 0) return { device: deviceName, page: spec.name, pass: true, count: 0, details: ['no checkboxes'] };

    // Look boxes up by id/name, not position: a one-shot action (e.g. "clear
    // token") can disappear after Save and shift every index after it.
    const key = (box) => box.id || box.name || `#${box.index}`;
    const input = (box) =>
        box.id ? page.locator(`input[type=checkbox][id="${box.id}"]`)
            : box.name ? page.locator(`form input[type=checkbox][name="${box.name}"]`).first()
            : page.locator('form input[type=checkbox]').nth(box.index);
    const states = () =>
        page.$$eval('form input[type=checkbox]', (inputs) => Object.fromEntries(inputs.map((i, n) => [i.id || i.name || `#${n}`, i.checked])));
    const target = (box) => (box.hasLabel ? page.locator(`label[for="${box.id}"]`) : input(box));
    const flipAll = async (list, label) => {
        for (const box of list) {
          try {
            const handle = target(box);
            await handle.scrollIntoViewIfNeeded({ timeout: 5000 });
            // The styled tick is a ::before/::after drawn 20px left of the label box,
            // so shoot the label plus a margin rather than the label element alone.
            const shot = async () => {
                const b = await handle.boundingBox();
                const x = Math.max(0, b.x - 28);
                return page.screenshot({ clip: { x, y: Math.max(0, b.y - 4), width: b.width + (b.x - x) + 4, height: b.height + 8 } });
            };
            const before = await shot();
            await handle.click();
            await page.waitForTimeout(250); // border/color transition
            const after = await shot();
            const now = await input(box).isChecked();
            const expected = label === 'flip' ? !box.checked : box.checked;
            if (now !== expected) details.push(`${box.name || box.id}: click didn't change the checkbox`);
            if (before.equals(after)) details.push(`${box.name || box.id}: tick didn't visibly change (${label})`);
          } catch (error) {
            details.push(`${box.name || box.id}: ${String(error.message).split('\n')[0]}`);
          }
        }
    };
    const save = async (formIndex) => {
        const form = page.locator('form').nth(formIndex);
        const submit = form.locator('button[type=submit], input[type=submit]').first();
        await Promise.all([page.waitForLoadState('networkidle'), page.waitForURL(() => true), submit.click()]);
        await page.waitForLoadState('networkidle');
    };

    const forms = [...new Set(togglable.map((b) => b.form))];
    for (const form of forms) {
        const list = togglable.filter((b) => b.form === form);
        await flipAll(list, 'flip');
        await save(form);
        await page.goto(url, { waitUntil: 'networkidle' });
        const current = await states();
        for (const box of list) {
            if ((spec.actions || []).includes(box.name)) continue; // one-shot actions (e.g. "clear token") don't persist
            if (!(key(box) in current)) details.push(`${box.name || box.id}: gone after Save + reload`);
            else if (current[key(box)] === box.checked) details.push(`${box.name || box.id}: didn't survive Save + reload`);
        }
        // Put it back.
        const back = list
            .filter((b) => key(b) in current && current[key(b)] !== b.checked)
            .map((b) => ({ ...b, checked: current[key(b)] }));
        await flipAll(back, 'flip');
        await save(form);
        await page.goto(url, { waitUntil: 'networkidle' });
        const restored = await states();
        for (const box of list) {
            if ((spec.actions || []).includes(box.name)) continue;
            if (restored[key(box)] !== box.checked) details.push(`${box.name || box.id}: couldn't restore`);
        }
    }
    return { device: deviceName, page: spec.name, pass: details.length === 0, count: togglable.length, details };
}

main().catch((error) => {
    console.error(error);
    process.exit(2);
});
