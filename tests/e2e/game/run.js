#!/usr/bin/env node
/*
 * In-game tests (TESTING.md section 3): real Fabric/Paper servers on Wings,
 * a mineflayer bot, the doorbell daemon, and the panel's client API.
 *
 *   node game/run.js [--only version,optimize,sleep,doorbell,limits,cord]
 *
 * Needs `./run.sh up` first. Never more than two 2 GB servers run at once.
 * Results go to .runtime/results/game.json.
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const mineflayer = require('mineflayer');
const mc = require('minecraft-protocol');

const E2E = path.resolve(__dirname, '..');
const RT = path.join(E2E, '.runtime');
const seed = JSON.parse(fs.readFileSync(path.join(RT, 'seed.json'), 'utf8'));
const BASE = 'http://127.0.0.1:8080';
const MC_VERSION = '1.21.11'; // what the staged servers really run (the egg variable says "latest")
const VOLUMES = '/var/lib/pterodactyl/volumes';
const SERVERS = seed.servers;
const OWNER = { fabric: 'player', paper: 'packer', 'paper-spare': 'packer' };

const only = (() => {
    const i = process.argv.indexOf('--only');
    return i > -1 ? process.argv[i + 1].split(',') : null;
})();

const results = [];
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const log = (...args) => console.log(new Date().toISOString().slice(11, 19), ...args);

// ---- panel ----------------------------------------------------------------

async function api(name, method, url, body) {
    const server = SERVERS[name];
    // Daemon control (power, ...) lives under /servers/wings/{id} in this fork.
    const prefix = url.startsWith('wings:') ? `servers/wings/${server.identifier}` : `servers/${server.identifier}`;
    url = url.replace(/^wings:/, '');
    const response = await fetch(`${BASE}/api/client/${prefix}${url}`, {
        method,
        headers: {
            Authorization: `Bearer ${seed.keys[OWNER[name]]}`,
            Accept: 'application/json',
            'Content-Type': 'application/json',
        },
        body: body ? JSON.stringify(body) : undefined,
    });
    const text = await response.text();
    let json = null;
    try {
        json = text ? JSON.parse(text) : null;
    } catch {
        json = { raw: text.slice(0, 300) };
    }
    const message = json?.errors?.map((e) => e.detail).join(' ') || null;
    return { status: response.status, json, message };
}

function probe(action, args = {}) {
    const out = execFileSync(
        'docker',
        ['compose', '-f', path.join(E2E, 'compose.yaml'), 'exec', '-T', 'panel', 'php', 'tests/e2e/stack/probe.php', action, JSON.stringify(args)],
        { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] },
    );
    return JSON.parse(out.trim().split('\n').pop());
}

async function state(name) {
    const r = await api(name, 'GET', '/resources');
    return r.json?.attributes?.current_state ?? `http ${r.status}`;
}

const power = (name, signal) => api(name, 'POST', 'wings:/power', { signal });

async function waitFor(what, fn, timeoutMs, everyMs = 3000) {
    const end = Date.now() + timeoutMs;
    let last;
    while (Date.now() < end) {
        last = await fn();
        if (last) return last;
        await sleep(everyMs);
    }
    throw new Error(`timed out waiting for ${what}`);
}

const waitState = (name, wanted, timeoutMs = 240000) =>
    waitFor(`${name} ${wanted}`, async () => ((await state(name)) === wanted ? wanted : null), timeoutMs);

async function ensureOffline(name) {
    if ((await state(name)) === 'offline') return;
    await power(name, 'kill');
    await waitState(name, 'offline', 60000);
}

async function startAndWait(name) {
    const r = await power(name, 'start');
    if (r.status !== 204) throw new Error(`start ${name}: HTTP ${r.status} ${r.message ?? ''}`);
    // Fail fast when it crashes during boot: back to offline after it was starting
    // (or still offline 20s after the start was accepted).
    const started = Date.now();
    let seenStarting = false;
    await waitFor(`${name} running`, async () => {
        const now = await state(name);
        if (now === 'starting') seenStarting = true;
        if (now === 'offline' && (seenStarting || Date.now() - started > 20000)) {
            const tail = read(vol(name, 'logs', 'latest.log')).trim().split('\n').slice(-3).join(' | ');
            throw new Error(`${name} crashed during boot (log: ${tail.slice(0, 300)})`);
        }
        return now === 'running';
    }, 240000, 2000);
}

// ---- files on the Wings volume ---------------------------------------------

const vol = (name, ...parts) => path.join(VOLUMES, SERVERS[name].uuid, ...parts);
const read = (file) => (fs.existsSync(file) ? fs.readFileSync(file, 'utf8') : '');
const list = (dir) => (fs.existsSync(dir) ? fs.readdirSync(dir) : []);

// ---- Minecraft clients -----------------------------------------------------

function flatten(reason) {
    if (reason == null) return '';
    if (typeof reason === 'string') {
        try {
            return flatten(JSON.parse(reason));
        } catch {
            return reason;
        }
    }
    if (Array.isArray(reason)) return reason.map(flatten).join('');
    if (typeof reason === 'object') {
        if (reason.type === 'compound' && reason.value) return flatten(unnbt(reason));
        return (reason.text ?? reason.translate ?? '') + (reason.extra ? flatten(reason.extra) : '');
    }
    return String(reason);
}

function unnbt(tag) {
    if (tag?.type === 'compound') return Object.fromEntries(Object.entries(tag.value).map(([k, v]) => [k, unnbt(v)]));
    if (tag?.type === 'list') return tag.value.value.map((v) => unnbt({ type: tag.value.type, value: v }));
    return tag?.value ?? tag;
}

/** Join as a bot. Resolves {spawned, kicked, error}; leaves after stayMs. */
function join(name, username = 'E2EBot', stayMs = 3000) {
    return new Promise((resolve) => {
        const bot = mineflayer.createBot({
            host: seed.ip,
            port: SERVERS[name].port,
            username,
            auth: 'offline',
            version: MC_VERSION,
            hideErrors: true,
        });
        let done = false;
        const finish = (result) => {
            if (done) return;
            done = true;
            clearTimeout(timer);
            try {
                bot.quit();
            } catch {}
            resolve(result);
        };
        const timer = setTimeout(() => finish({ spawned: false, error: 'timeout' }), 60000);
        bot.once('spawn', () => setTimeout(() => finish({ spawned: true }), stayMs));
        bot.once('kicked', (reason) => finish({ spawned: false, kicked: flatten(reason) }));
        bot.once('error', (error) => finish({ spawned: false, error: String(error.message || error) }));
        bot.once('end', (reason) => finish({ spawned: false, error: `ended: ${reason}` }));
    });
}

async function ping(name) {
    try {
        const r = await mc.ping({ host: seed.ip, port: SERVERS[name].port, version: MC_VERSION, closeTimeout: 8000 });
        return { motd: flatten(r.description), version: r.version?.name, players: r.players };
    } catch (error) {
        return { error: String(error.message || error) };
    }
}

// ---- test bookkeeping ------------------------------------------------------

async function check(id, title, fn) {
    const group = id.split('.')[0];
    if (only && !only.includes(group)) return;
    log(`▶ ${id} ${title}`);
    const details = [];
    let pass = false;
    try {
        pass = (await fn(details)) !== false && !details.some((d) => d.startsWith('✗'));
    } catch (error) {
        details.push(`✗ ${String(error.message || error).split('\n')[0]}`);
    }
    results.push({ id, title, pass, details });
    log(`${pass ? '✓' : '✗'} ${id}${details.length ? '\n    ' + details.join('\n    ') : ''}`);
    save();
}

const expect = (details, ok, text) => {
    details.push(`${ok ? '✓' : '✗'} ${text}`);
    return ok;
};

function save() {
    fs.mkdirSync(path.join(RT, 'results'), { recursive: true });
    fs.writeFileSync(path.join(RT, 'results', 'game.json'), JSON.stringify({ when: new Date().toISOString(), results }, null, 2));
}

// ---- the tests ---------------------------------------------------------------

async function main() {
    log('resetting: all servers off, sleep/doorbell/box state cleared');
    for (const name of Object.keys(SERVERS)) {
        await ensureOffline(name);
        probe('sleep-reset', { server: SERVERS[name].id });
    }
    probe('box', { nodes: {}, ram_reserve_mb: 0 });

    // 1. Version detection ---------------------------------------------------
    for (const name of ['fabric', 'paper']) {
        await check(`version.${name}`, `panel detects ${MC_VERSION} on ${name} with MINECRAFT_VERSION=latest`, async (d) => {
            const logText = read(vol(name, 'logs', 'latest.log'));
            const real = /Starting minecraft server version (\S+)/.exec(logText)?.[1];
            if (real) expect(d, real === MC_VERSION, `server log says it runs ${real}`);
            else d.push(`  no server log yet; staged as ${MC_VERSION}`);
            const target = probe('target', { server: SERVERS[name].id });
            if (target.detail) d.push(`  detail: ${JSON.stringify(target.detail)}`);
            expect(d, target.minecraft === MC_VERSION, `panel detects ${target.minecraft}`);
        });
    }

    // 2. Auto-optimize (Fabric) ---------------------------------------------
    await check('optimize.run', 'mods land in /mods, the server boots and the bot joins', async (d) => {
        const name = 'fabric';
        await ensureOffline(name);
        probe('optimize-reset', { server: SERVERS[name].id });
        for (const file of list(vol(name, 'mods'))) fs.rmSync(vol(name, 'mods', file), { force: true });
        const run = await api(name, 'POST', '/dacatz/optimize/run');
        expect(d, run.status < 300, `POST optimize/run → HTTP ${run.status}`);
        const row = await waitFor('optimize to pick mods', async () => {
            const r = probe('optimize', { server: SERVERS[name].id });
            return r && !['pending', 'running'].includes(r.status) ? r : null;
        }, 180000, 5000);
        expect(d, row.status === 'awaiting_boot', `status ${row.status}${row.notice ? ` (${row.notice})` : ''}`);
        expect(d, row.minecraft === MC_VERSION, `optimized for Minecraft ${row.minecraft}`);
        const added = (row.added || []).map((a) => a.file);
        const onDisk = list(vol(name, 'mods'));
        expect(d, added.length > 0, `added ${added.length} mod(s): ${added.join(', ')}`);
        if (row.skipped?.length) d.push(`  skipped: ${row.skipped.map((s) => `${s.slug} (${s.reason})`).join(', ')}`);
        expect(d, added.every((f) => onDisk.includes(f)), 'every added jar is in /mods');
        await startAndWait(name);
        expect(d, true, 'server boots with the mods');
        const bot = await join(name);
        expect(d, bot.spawned, `bot joins${bot.kicked ? `: kicked "${bot.kicked}"` : bot.error ? `: ${bot.error}` : ''}`);
        const final = await waitFor('optimize to confirm the boot', async () => {
            const r = probe('optimize', { server: SERVERS[name].id });
            return r.status !== 'awaiting_boot' ? r : null;
        }, 180000, 5000);
        expect(d, final.status === 'done', `after boot: ${final.status}`);
        await ensureOffline(name);
    });

    await check('optimize.rollback', 'a forced crash (broken jar) rolls back and shows the notice', async (d) => {
        const name = 'fabric';
        await ensureOffline(name);
        const run = await api(name, 'POST', '/dacatz/optimize/run');
        expect(d, run.status < 300, `POST optimize/run → HTTP ${run.status}`);
        const row = await waitFor('optimize to run', async () => {
            const r = probe('optimize', { server: SERVERS[name].id });
            return r && r.status === 'awaiting_boot' && !r.boot_started_at ? r : null;
        }, 180000, 5000);
        const added = (row.added || []).map((a) => a.file);
        const broken = vol(name, 'mods', 'zz-e2e-broken.jar');
        fs.writeFileSync(broken, 'this is not a jar');
        execFileSync('chown', ['pterodactyl:pterodactyl', broken]);
        const start = await power(name, 'start');
        expect(d, start.status === 204, `start → HTTP ${start.status}`);
        const final = await waitFor('the rollback', async () => {
            const r = probe('optimize', { server: SERVERS[name].id });
            return ['rolled_back', 'done', 'failed'].includes(r.status) ? r : null;
        }, 300000, 5000);
        fs.rmSync(broken, { force: true });
        expect(d, final.status === 'rolled_back', `status ${final.status}`);
        expect(d, !!final.notice, `notice: ${final.notice}`);
        const left = list(vol(name, 'mods')).filter((f) => added.includes(f));
        expect(d, left.length === 0, `added mods removed from /mods (${left.length} left)`);
        const shown = await api(name, 'GET', '/dacatz/optimize');
        expect(d, !!shown.json?.notice && !shown.json?.notice_dismissed, 'client API shows the notice');
        await ensureOffline(name);
    });

    // 3. Auto-sleep (Paper, concurrent plan) ----------------------------------
    await check('sleep.stop', 'empty for 1 minute → the server stops and frees concurrent quota', async (d) => {
        const name = 'paper';
        probe('sleep-settings', { min_minutes: 1 });
        const put = await api(name, 'PUT', '/dacatz/sleep', { mode: 'on', minutes: 1, wake_on_join: true });
        expect(d, put.status < 300, `PUT sleep (on, 1 minute, wake on join) → HTTP ${put.status} ${put.message ?? ''}`);
        await startAndWait(name);
        const bot = await join(name, 'E2EBot', 5000);
        expect(d, bot.spawned, `bot joins and leaves${bot.kicked ? `: kicked "${bot.kicked}"` : bot.error ? `: ${bot.error}` : ''}`);
        const left = Date.now();
        await waitFor('auto-sleep to stop the server', async () => {
            const row = probe('sleep', { server: SERVERS[name].id });
            return row?.sleeping && (await state(name)) === 'offline' ? row : null;
        }, 360000, 10000);
        expect(d, true, `stopped and marked sleeping ${Math.round((Date.now() - left) / 1000)}s after the bot left`);
        // Quota freed: the spare (also 2 GB, plan allows 2.5 GB running) can start now.
        const spare = await power('paper-spare', 'start');
        expect(d, spare.status === 204, `spare server starts on the freed quota → HTTP ${spare.status} ${spare.message ?? ''}`);
        await waitState('paper-spare', 'running');
    });

    await check('limits.concurrent', 'concurrent plan refuses a start (panel and doorbell kick)', async (d) => {
        // paper-spare is running from sleep.stop; paper sleeps under the doorbell.
        if ((await state('paper-spare')) !== 'running') await startAndWait('paper-spare');
        probe('doorbell-reset', { server: SERVERS.paper.id });
        const refused = await power('paper', 'start');
        expect(d, refused.status === 409, `panel start → HTTP ${refused.status}: ${refused.message}`);
        expect(d, /Stop something first/.test(refused.message ?? ''), 'message names the plan limit');
        await sleep(8000); // doorbell poll
        const bot = await join('paper');
        expect(d, !bot.spawned && /Stop something first/.test(bot.kicked ?? ''), `doorbell kick: "${bot.kicked ?? bot.error}"`);
        expect(d, (await state('paper')) === 'offline', 'paper stays offline');
        await ensureOffline('paper-spare');
    });

    // 4. Doorbell ------------------------------------------------------------
    await check('doorbell.ping', 'a status ping shows the sleeping MOTD and does not wake', async (d) => {
        probe('doorbell-reset', { server: SERVERS.paper.id });
        await sleep(6000);
        const r = await ping('paper');
        expect(d, /Sleeping/i.test(r.motd ?? ''), `MOTD "${r.motd ?? r.error}", version "${r.version}"`);
        await sleep(8000);
        expect(d, (await state('paper')) === 'offline', 'still offline after the ping');
    });

    await check('doorbell.wake', 'a login gets the waking kick, the server starts, the bot rejoins', async (d) => {
        const bot = await join('paper', 'E2EWaker');
        expect(d, /Waking up/.test(bot.kicked ?? ''), `kick: "${bot.kicked ?? bot.error}"`);
        await waitState('paper', 'running');
        expect(d, true, 'server running');
        const again = await join('paper', 'E2EWaker');
        expect(d, again.spawned, `rejoin after boot${again.kicked ? `: kicked "${again.kicked}"` : again.error ? `: ${again.error}` : ''}`);
        const bind = /FAILED TO BIND/i.test(read(vol('paper', 'logs', 'latest.log')));
        expect(d, !bind, 'no port bind failure in the server log');
    });

    await check('doorbell.ratelimit', 'a second wake inside 2 minutes is refused', async (d) => {
        await ensureOffline('paper');
        probe('mark-sleeping', { server: SERVERS.paper.id });
        await sleep(8000);
        const bot = await join('paper', 'E2EWaker');
        expect(d, /woken a moment ago/.test(bot.kicked ?? ''), `kick: "${bot.kicked ?? bot.error}"`);
        await sleep(8000);
        expect(d, (await state('paper')) === 'offline', 'server stays offline');
    });

    await check('doorbell.release', 'a panel Start while the doorbell holds the port starts cleanly', async (d) => {
        const held = await ping('paper');
        expect(d, /Sleeping/i.test(held.motd ?? ''), `doorbell holds the port ("${held.motd ?? held.error}")`);
        await startAndWait('paper');
        const text = read(vol('paper', 'logs', 'latest.log'));
        expect(d, !/FAILED TO BIND|Address already in use/i.test(text), 'no port bind failure in the server log');
        const bot = await join('paper');
        expect(d, bot.spawned, `bot joins${bot.kicked ? `: kicked "${bot.kicked}"` : bot.error ? `: ${bot.error}` : ''}`);
        await ensureOffline('paper');
    });

    // 5. Box guard -----------------------------------------------------------
    await check('limits.box', 'the box limit refuses a start (panel and doorbell kick)', async (d) => {
        await ensureOffline('paper');
        probe('mark-sleeping', { server: SERVERS.paper.id });
        probe('doorbell-reset', { server: SERVERS.paper.id });
        // The machine "has" 3000 MB; the Fabric server (allocated plan) always counts 2 GB.
        probe('box', { nodes: { [seed.node.id]: { memory_mb: 3000 } }, ram_reserve_mb: 0 });
        try {
            const refused = await power('paper', 'start');
            expect(d, refused.status === 409, `panel start → HTTP ${refused.status}: ${refused.message}`);
            expect(d, /only has .* RAM free/.test(refused.message ?? ''), 'message names the machine limit');
            await sleep(8000);
            const bot = await join('paper');
            expect(d, !bot.spawned && /only has .* RAM free/.test(bot.kicked ?? ''), `doorbell kick: "${bot.kicked ?? bot.error}"`);
            expect(d, (await state('paper')) === 'offline', 'paper stays offline');
        } finally {
            probe('box', { nodes: {}, ram_reserve_mb: 0 });
            probe('sleep-reset', { server: SERVERS.paper.id });
        }
    });

    // 6. Cord (Fabric) -------------------------------------------------------
    await check('cord.install', 'the right SDLink build lands, the config is rendered, the mod loads', async (d) => {
        const name = 'fabric';
        await ensureOffline(name);
        // A placeholder token: no real Discord here, so we stop at "config correct and mod loads".
        const channel = '123456789012345678';
        probe('cord-settings', { bot_token: 'e2e-placeholder-token', channel_id: channel });
        // Start clean: Cord off, no SDLink or its libraries in /mods (prod
        // Fabric servers often have none of them).
        await api(name, 'PUT', '/dacatz/cord', { enabled: false });
        await waitFor('Cord to turn off', async () => {
            const r = probe('cord', { server: SERVERS[name].id });
            return !r || ['off', 'failed'].includes(r.status) ? true : null;
        }, 60000, 2000);
        const libraries = /^(simplediscordlink|sdlink|craterlib|fabric-api)/i;
        for (const file of list(vol(name, 'mods'))) if (libraries.test(file)) fs.rmSync(vol(name, 'mods', file), { force: true });
        const put = await api(name, 'PUT', '/dacatz/cord', { enabled: true });
        expect(d, put.status < 300, `PUT cord enabled → HTTP ${put.status} ${put.message ?? ''}`);
        const row = await waitFor('Cord to install', async () => {
            const r = probe('cord', { server: SERVERS[name].id });
            return r && r.status !== 'installing' ? r : null;
        }, 180000, 5000);
        expect(d, row.status === 'active', `status ${row.status}${row.error ? `: ${row.error}` : ''}`);
        expect(d, row.minecraft === MC_VERSION && row.loader === 'fabric', `built for ${row.loader} ${row.minecraft}`);
        const mods = list(vol(name, 'mods'));
        expect(d, !!row.jar && mods.includes(row.jar), `jar in /mods: ${row.jar}`);
        const deps = mods.filter((f) => f !== row.jar && libraries.test(f));
        expect(d, deps.length >= 2, `required libraries added: ${deps.join(', ') || 'none'}`);
        const config = read(vol(name, 'config', 'simple-discord-link.toml'));
        expect(d, config.includes(channel) && config.includes('e2e-placeholder-token') && !config.includes('{{'), 'config rendered from the template (token, channel, no placeholders left)');
        await startAndWait(name);
        const text = read(vol(name, 'logs', 'latest.log'));
        const loaded = /sdlink|simple.?discord.?link/i.test(text.split('\n').slice(0, 400).join('\n'));
        expect(d, loaded, 'Fabric lists the SDLink mod at boot');
        await ensureOffline(name);
        await api(name, 'PUT', '/dacatz/cord', { enabled: false });
        await waitFor('Cord to turn off', async () => (probe('cord', { server: SERVERS[name].id })?.status === 'off' ? true : null), 60000, 2000);
        const leftover = list(vol(name, 'mods'));
        expect(d, !leftover.includes(row.jar), 'turning Cord off removes the SDLink jar');
    });

    save();
    const failed = results.filter((r) => !r.pass).length;
    log(`${results.length} checks, ${failed} failed`);
    process.exitCode = failed ? 1 : 0;
}

main().catch((error) => {
    console.error(error);
    save();
    process.exit(2);
});
