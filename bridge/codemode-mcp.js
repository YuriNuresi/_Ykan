#!/usr/bin/env node
'use strict';
// Ykan Code Mode: server MCP (stdio) con solo 3 strumenti al posto di decine:
//   search(query)       → cerca nel catalogo (skill tue e dei plugin, agenti, riferimenti ovh-yuri, modalità)
//   execute(code)       → esegue uno script JS (async) con helper read/list/grep/skill/write; ogni chiamata
//                          passa dal permesso di Claude Code, write fa sempre un backup prima di scrivere
//   modalita(id)        → regole + indice skill di una modalità di Ykan (da ~/.claude/skills/modalità/modes.json)
// Nessuna dipendenza: JSON-RPC a righe su stdin/stdout. Installato da Ykan → Claude → Connettori.

const fs = require('fs');
const path = require('path');
const os = require('os');
const vm = require('vm');

const HOME = path.join(os.homedir(), '.claude');
const BACKUP = path.join(os.homedir(), '.ykan-codemode-backups');

function readJson(f, d) { try { return JSON.parse(fs.readFileSync(f, 'utf8')); } catch (_) { return d; } }
function frontmatter(raw) {
    const m = raw.match(/^---\r?\n([\s\S]*?)\r?\n---/);
    const out = {};
    if (m) for (const l of m[1].split(/\r?\n/)) { const mm = l.match(/^([\w-]+):\s*(.*)$/); if (mm) out[mm[1]] = mm[2].replace(/^["']|["']$/g, ''); }
    return out;
}

// Catalogo: [{kind, name, description, file}]
function catalog() {
    const out = [];
    const skillDir = (dir, prefix) => {
        if (!fs.existsSync(dir)) return;
        for (const n of fs.readdirSync(dir)) {
            const f = path.join(dir, n, 'SKILL.md');
            if (!fs.existsSync(f)) continue;
            const fm = frontmatter(fs.readFileSync(f, 'utf8'));
            out.push({ kind: 'skill', name: prefix + (fm.name || n), description: fm.description || '', file: f });
            const ref = path.join(dir, n, 'ref');
            if (fs.existsSync(ref)) for (const r of fs.readdirSync(ref).filter(x => x.endsWith('.md')))
                out.push({ kind: 'riferimento', name: prefix + (fm.name || n) + '/ref/' + r, description: 'dettaglio della skill ' + (fm.name || n), file: path.join(ref, r) });
        }
    };
    skillDir(path.join(HOME, 'skills'), '');
    const installed = (readJson(path.join(HOME, 'plugins', 'installed_plugins.json'), {}).plugins) || {};
    for (const [key, entries] of Object.entries(installed)) {
        const e = [].concat(entries).filter(x => x && x.installPath).pop();
        if (!e || !fs.existsSync(e.installPath)) continue;
        const p = key.split('@')[0];
        skillDir(path.join(e.installPath, 'skills'), p + ':');
        const ag = path.join(e.installPath, 'agents');
        if (fs.existsSync(ag)) for (const a of fs.readdirSync(ag).filter(x => x.endsWith('.md'))) {
            const f = path.join(ag, a), fm = frontmatter(fs.readFileSync(f, 'utf8'));
            out.push({ kind: 'agente', name: p + ':' + (fm.name || a.replace(/\.md$/, '')), description: fm.description || '', file: f });
        }
    }
    const modes = readJson(path.join(HOME, 'skills', 'modalità', 'modes.json'), { modes: [] }).modes || [];
    for (const m of modes) out.push({ kind: 'modalità', name: m.id, description: (m.name || '') + ': ' + (m.rules || ''), file: '' });
    return out;
}

function search(query, limit) {
    const words = String(query || '').toLowerCase().split(/\s+/).filter(Boolean);
    const scored = catalog().map(x => {
        const hay = (x.name + ' ' + x.description).toLowerCase();
        let sc = 0;
        for (const w of words) { if (x.name.toLowerCase().includes(w)) sc += 3; else if (hay.includes(w)) sc += 1; }
        return [sc, x];
    }).filter(([sc]) => sc > 0).sort((a, b) => b[0] - a[0]).slice(0, limit || 15);
    return scored.map(([, x]) => ({ kind: x.kind, name: x.name, description: x.description.slice(0, 240), file: x.file,
        tokens: x.file ? Math.ceil(fs.statSync(x.file).size / 4) : 0 }));
}

function backupFile(abs) {
    if (!fs.existsSync(abs)) return null;
    const stamp = new Date().toISOString().replace(/[:.]/g, '-');
    const dest = path.join(BACKUP, stamp, abs.replace(/[:\\/]+/g, '_'));
    fs.mkdirSync(path.dirname(dest), { recursive: true });
    fs.copyFileSync(abs, dest);
    return dest;
}

async function execute(code) {
    const logs = [];
    const writes = [];
    const helpers = {
        read: (f, maxChars) => { const t = fs.readFileSync(f, 'utf8'); return maxChars ? t.slice(0, maxChars) : t; },
        list: d => fs.readdirSync(d, { withFileTypes: true }).map(e => e.name + (e.isDirectory() ? '/' : '')),
        exists: f => fs.existsSync(f),
        grep: (pattern, dir, opts = {}) => {
            const re = new RegExp(pattern, opts.flags || 'i'), hits = [], max = opts.max || 100;
            const walk = d => {
                for (const e of fs.readdirSync(d, { withFileTypes: true })) {
                    if (hits.length >= max || /^(node_modules|\.git|vendor)$/.test(e.name)) continue;
                    const f = path.join(d, e.name);
                    if (e.isDirectory()) walk(f);
                    else if (fs.statSync(f).size < 2e6) fs.readFileSync(f, 'utf8').split('\n').forEach((l, i) => { if (hits.length < max && re.test(l)) hits.push(f + ':' + (i + 1) + ': ' + l.trim().slice(0, 200)); });
                }
            };
            walk(dir);
            return hits;
        },
        search: (q, n) => search(q, n),
        skill: name => { const x = catalog().find(c => c.name === name); if (!x || !x.file) throw new Error('non trovato: ' + name); return fs.readFileSync(x.file, 'utf8'); },
        write: (f, content) => { const b = backupFile(f); fs.mkdirSync(path.dirname(f), { recursive: true }); fs.writeFileSync(f, content, 'utf8'); writes.push({ file: f, backup: b }); return b; },
        log: (...a) => logs.push(a.map(x => typeof x === 'string' ? x : JSON.stringify(x, null, 1)).join(' ')),
        path, env: { home: os.homedir() }
    };
    const ctx = vm.createContext(Object.assign({ console: { log: helpers.log } }, helpers));
    const result = await vm.runInContext('(async () => {\n' + code + '\n})()', ctx, { timeout: 30000 });
    return { result, logs, writes };
}

function modalita(id) {
    const modes = readJson(path.join(HOME, 'skills', 'modalità', 'modes.json'), { modes: [] }).modes || [];
    const k = String(id || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/^p-/, '');
    const m = modes.find(x => [x.id.replace(/^p-/, ''), ...(x.alias || [])].some(a => a.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '') === k));
    if (!m) return { error: 'modalità non trovata', disponibili: modes.map(x => x.id + ' (' + x.name + ')') };
    return m;
}

const TOOLS = [
    { name: 'search', description: 'Cerca nel catalogo di Yuri (skill, riferimenti, agenti, modalità). Restituisce nome, descrizione, file e token: leggi il file con execute solo se serve.',
        inputSchema: { type: 'object', properties: { query: { type: 'string' }, limit: { type: 'number' } }, required: ['query'] } },
    { name: 'execute', description: 'Esegue JS async sul PC. Helper: read(f,max?), list(dir), exists(f), grep(re,dir,{max}), search(q), skill(nome), write(f,testo) (fa backup prima), log(...). Usa return per il risultato. Scrivi solo con conferma di Yuri.',
        inputSchema: { type: 'object', properties: { code: { type: 'string' } }, required: ['code'] } },
    { name: 'modalita', description: 'Regole e indice skill di una modalità Ykan (id o alias, es. ui, dati, fix).',
        inputSchema: { type: 'object', properties: { id: { type: 'string' } }, required: ['id'] } }
];

function send(msg) { process.stdout.write(JSON.stringify(msg) + '\n'); }
async function handle(msg) {
    const { id, method, params } = msg;
    if (method === 'initialize') return send({ jsonrpc: '2.0', id, result: { protocolVersion: (params && params.protocolVersion) || '2024-11-05', capabilities: { tools: {} }, serverInfo: { name: 'ykan-codemode', version: '1.0.0' } } });
    if (method === 'tools/list') return send({ jsonrpc: '2.0', id, result: { tools: TOOLS } });
    if (method === 'ping') return send({ jsonrpc: '2.0', id, result: {} });
    if (method === 'tools/call') {
        try {
            const a = params.arguments || {};
            const r = params.name === 'search' ? search(a.query, a.limit) : params.name === 'execute' ? await execute(String(a.code || '')) : params.name === 'modalita' ? modalita(a.id) : null;
            if (r === null) throw new Error('strumento sconosciuto');
            return send({ jsonrpc: '2.0', id, result: { content: [{ type: 'text', text: JSON.stringify(r, null, 1).slice(0, 100000) }] } });
        } catch (e) {
            return send({ jsonrpc: '2.0', id, result: { isError: true, content: [{ type: 'text', text: String((e && e.message) || e) }] } });
        }
    }
    if (id !== undefined) send({ jsonrpc: '2.0', id, error: { code: -32601, message: 'metodo non supportato: ' + method } });
}

let buf = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', d => {
    buf += d;
    let i;
    while ((i = buf.indexOf('\n')) >= 0) {
        const line = buf.slice(0, i).trim(); buf = buf.slice(i + 1);
        if (!line) continue;
        let msg; try { msg = JSON.parse(line); } catch (_) { continue; }
        handle(msg);
    }
});

if (require.main === module && process.argv[2] === '--test') {
    console.error(JSON.stringify(search(process.argv[3] || 'php review', 5), null, 1));
    process.exit(0);
}
