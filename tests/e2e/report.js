#!/usr/bin/env node
/*
 * Summarises .runtime/results/{ui,game}.json into .runtime/results/report.md
 * (pass/fail per check, the findings per device) and prints it. The PROGRESS.md
 * "Test run" section is written from this.
 */
const fs = require('fs');
const path = require('path');

const dir = path.join(__dirname, '.runtime', 'results');
const load = (name) => {
    const file = path.join(dir, name);
    return fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : null;
};
const ui = load('ui.json');
const game = load('game.json');
const out = [];
const mark = (pass) => (pass ? 'pass' : 'FAIL');

if (ui) {
    out.push('## UI (Playwright)', '');
    const devices = [...new Set(ui.pages.map((p) => p.device))];
    const pages = [...new Set(ui.pages.map((p) => p.page))];
    out.push(`| page | ${devices.join(' | ')} |`, `|---|${devices.map(() => '---').join('|')}|`);
    for (const page of pages) {
        const cells = devices.map((device) => {
            const entry = ui.pages.find((p) => p.page === page && p.device === device);
            if (!entry) return '-';
            const failed = Object.entries(entry.checks).filter(([, c]) => !c.pass).map(([k]) => k);
            return failed.length ? `FAIL: ${failed.join(', ')}` : 'pass';
        });
        out.push(`| ${page} | ${cells.join(' | ')} |`);
    }
    out.push('');
    const findings = {};
    for (const entry of ui.pages) {
        for (const [check, result] of Object.entries(entry.checks)) {
            if (result.pass) continue;
            for (const detail of result.details || []) {
                const key = `${entry.page} · ${check} · ${typeof detail === 'string' ? detail : JSON.stringify(detail)}`;
                (findings[key] ||= new Set()).add(entry.device);
            }
        }
    }
    if (Object.keys(findings).length) {
        out.push('Findings:', '');
        for (const [key, devs] of Object.entries(findings)) out.push(`- ${key} (${[...devs].join(', ')})`);
        out.push('');
    }
    out.push('Admin checkboxes (click, visible tick, Save + reload, restore):', '');
    for (const c of ui.checkboxes) {
        out.push(`- ${mark(c.pass)} ${c.device} ${c.page} (${c.count} boxes)${c.pass ? '' : ': ' + c.details.join('; ')}`);
    }
    if (ui.stubbedExternal?.length) out.push('', `External requests stubbed: ${ui.stubbedExternal.join(', ')}`);
    out.push('');
}

if (game) {
    out.push('## In game (mineflayer)', '');
    for (const r of game.results) {
        out.push(`- ${mark(r.pass)} **${r.id}**: ${r.title}`);
        for (const d of r.details) out.push(`  - ${d.trim()}`);
    }
    out.push('');
}

const text = out.join('\n');
fs.mkdirSync(dir, { recursive: true });
fs.writeFileSync(path.join(dir, 'report.md'), text + '\n');
console.log(text);
const failed = (ui ? ui.pages.filter((p) => Object.values(p.checks).some((c) => !c.pass)).length + ui.checkboxes.filter((c) => !c.pass).length : 0)
    + (game ? game.results.filter((r) => !r.pass).length : 0);
process.exitCode = failed ? 1 : 0;
