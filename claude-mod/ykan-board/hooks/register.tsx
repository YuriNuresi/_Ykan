import { atom, read, update } from 'claude-code'
import type { EngineInterface, Register } from 'claude-code'

import type { ActiveCard, DocFile, GitFile, Panel, YkanMode, YkanTask } from '../types'

const PANE = 'ykan-board'
const TITLE = 'Ykan'
const DEFAULT_SERVER = 'https://ykan.portale3d.it'
const BRIDGE = 'http://127.0.0.1:51820'
// Un documento è "indietro" se il progetto ha commit più recenti di così.
const STALE_MS = 30 * 24 * 3600 * 1000

const panel = atom({ plugin: 'ykan-board', key: 'panel' } as const, null, { shape: 'panel-1' })
const docs = atom({ plugin: 'ykan-board', key: 'docs' } as const, [], { shape: 'docs-1' })
const project = atom({ plugin: 'ykan-board', key: 'project' } as const, null)
const error = atom({ plugin: 'ykan-board', key: 'error' } as const, null)
const busy = atom({ plugin: 'ykan-board', key: 'busy' } as const, null)
const active = atom({ plugin: 'ykan-board', key: 'active' } as const, null, { shape: 'active-1' })
const open = atom({ plugin: 'ykan-board', key: 'open' } as const, {}, { shape: 'open-1' })
const pending = atom({ plugin: 'ykan-board', key: 'pending' } as const, null, { shape: 'pending-1' })
const git = atom({ plugin: 'ykan-board', key: 'git' } as const, null, { shape: 'git-1' })
const diffs = atom({ plugin: 'ykan-board', key: 'diffs' } as const, {}, { shape: 'diffs-1' })
const loading = atom({ plugin: 'ykan-board', key: 'loading' } as const, true)

type Dollar = EngineInterface

const norm = (s: string) => s.toLowerCase().replace(/[_\s]/g, '').replace(/-main$/, '')
const msg = (err: unknown) => (err instanceof Error ? err.message : String(err))

type Link = { server: string; token: string; bridgeId: string }

// Stesso collegamento del Bridge: ~/.ykan-bridge-link.json (primo profilo), con il token che
// mcp.php accetta in X-Ykan-Key (OVH toglie Authorization).
async function readLink($: Dollar): Promise<Link> {
  const home = (await $.env.get('USERPROFILE')) ?? (await $.env.get('HOME')) ?? ''
  let raw: string
  try {
    raw = await $.fs.read(`${home}/.ykan-bridge-link.json`)
  } catch {
    throw new Error('Bridge non collegato: manca ~/.ykan-bridge-link.json')
  }
  const l = JSON.parse(raw) as { profiles?: Partial<Link>[] } & Partial<Link>
  const p = Array.isArray(l.profiles) ? l.profiles[0] : l
  if (!p?.token) throw new Error('Collegamento del Bridge senza token')
  return { server: (p.server ?? DEFAULT_SERVER).replace(/\/+$/, ''), token: p.token, bridgeId: String(p.bridgeId ?? '') }
}

let rpcId = 0

async function callYkan($: Dollar, tool: string, args?: Record<string, unknown>): Promise<string> {
  const link = await readLink($)
  const res = await $.http.fetch(`${link.server}/mcp.php`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Ykan-Key': link.token },
    body: JSON.stringify({ jsonrpc: '2.0', id: ++rpcId, method: 'tools/call', params: { name: tool, arguments: args ?? {} } }),
  })
  if (!res.ok) throw new Error(`mcp.php HTTP ${res.status}`)
  const body = JSON.parse(res.text) as {
    result?: { content?: { text?: string }[]; isError?: boolean }
    error?: { message?: string }
  }
  if (body.error) throw new Error(body.error.message ?? 'errore mcp.php')
  const text = (body.result?.content ?? []).map(b => b.text ?? '').join('\n')
  if (body.result?.isError) throw new Error(text)
  return text
}

const hex = (buf: ArrayBuffer) => [...new Uint8Array(buf)].map(b => b.toString(16).padStart(2, '0')).join('')

const sha256 = async (data: Uint8Array) => new Uint8Array(await crypto.subtle.digest('SHA-256', data))

// HMAC-SHA256 a mano: l'ambiente della mod ha solo crypto.subtle.digest.
async function hmac(key: Uint8Array, data: Uint8Array): Promise<string> {
  const k = new Uint8Array(64)
  k.set(key.length > 64 ? await sha256(key) : key)
  const inner = new Uint8Array(64 + data.length)
  const outer = new Uint8Array(64 + 32)
  for (let i = 0; i < 64; i++) {
    inner[i] = (k[i] ?? 0) ^ 0x36
    outer[i] = (k[i] ?? 0) ^ 0x5c
  }
  inner.set(data, 64)
  outer.set(await sha256(inner), 64)
  return hex((await sha256(outer)).buffer as ArrayBuffer)
}

// Biglietto del Bridge come lo firma la board: bid.uid.exp.hmac, chiave = sha256(token) in esadecimale.
async function bridgeTicket(link: Link): Promise<string> {
  const enc = new TextEncoder()
  const key = hex((await sha256(enc.encode(link.token))).buffer as ArrayBuffer)
  const exp = Math.floor(Date.now() / 1000) + 300
  const payload = `${link.bridgeId}.1.${exp}`
  return `${payload}.${await hmac(enc.encode(key), enc.encode(payload))}`
}

async function callBridge($: Dollar, path: string, body: unknown): Promise<unknown> {
  const link = await readLink($)
  const res = await $.http.fetch(BRIDGE + path, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Origin: DEFAULT_SERVER, 'X-Ykan-Ticket': await bridgeTicket(link) },
    body: JSON.stringify(body),
  })
  const j = JSON.parse(res.text || '{}') as { error?: string }
  if (!res.ok || j.error) throw new Error(`Bridge: ${j.error ?? 'HTTP ' + res.status}`)
  return j
}

// Trova il progetto Ykan della cartella di lavoro: override salvato, poi nome o cartella collegata.
async function detectProject($: Dollar): Promise<string | null> {
  const cwd = await $.session.cwd()
  const forced = (await $.store.get(`proj:${cwd}`)) as string | undefined
  if (forced) return forced
  const text = await callYkan($, 'list_projects')
  const segs = cwd.split(/[\\/]/).filter(Boolean).map(norm)
  for (const line of text.split('\n')) {
    const m = line.match(/^- (.+?) \[(?:folder: (.+?)|no folder linked)\]/)
    if (!m) continue
    const name = m[1] ?? ''
    const folder = (m[2] ?? '').split('/').filter(Boolean).pop() ?? ''
    if (segs.includes(norm(name)) || (folder && segs.includes(norm(folder)))) return name
  }
  return null
}

// Data di modifica dei documenti del progetto, confrontata con l'ultimo commit.
async function loadDocs($: Dollar, files: string[]): Promise<DocFile[]> {
  const cwd = await $.session.cwd()
  let lastCommit = 0
  try {
    const r = await $.process.run(['git', 'log', '-1', '--format=%ct'], { cwd })
    lastCommit = Number(r.stdout.trim()) * 1000 || 0
  } catch {
    // non è un repo git
  }
  const entries = await $.fs.list(cwd).catch(err => {
    $.ui.log(`ykan-board: cartella ${cwd} non letta: ${msg(err)}`)
    return []
  })
  return Promise.all(
    files.map(async path => {
      const hit = entries.find(e => e.name.toLowerCase() === path.toLowerCase())
      // Se l'elenco della cartella non ha il file, si chiede del file da solo (senza data).
      const exists = !!hit || (await $.fs.exists(`${cwd}/${path}`).catch(() => false))
      const mtimeMs = hit?.mtimeMs ?? 0
      return { path, exists, mtimeMs, isStale: !!hit && lastCommit > 0 && lastCommit - mtimeMs > STALE_MS }
    }),
  )
}

// File ancora da committare, con righe aggiunte/tolte rispetto a HEAD. null = non è un repo git.
async function loadGit($: Dollar): Promise<GitFile[] | null> {
  const cwd = await $.session.cwd()
  const status = await $.process.run(['git', 'status', '--porcelain', '-uall'], { cwd }).catch(() => null)
  if (!status || status.exitCode !== 0) return null
  const numstat = await $.process.run(['git', 'diff', '--numstat', 'HEAD'], { cwd }).catch(() => null)
  const counts = new Map<string, [number, number]>()
  for (const line of (numstat?.stdout ?? '').split('\n')) {
    const [a, d, path] = line.split('\t')
    if (path) counts.set(path, [Number(a) || 0, Number(d) || 0])
  }
  return status.stdout
    .split('\n')
    .filter(l => l.length > 3)
    .map(l => {
      const path = l.slice(3).replace(/^.* -> /, '').replace(/^"|"$/g, '')
      const [add, del] = counts.get(path) ?? [0, 0]
      return { path, status: l.slice(0, 2).trim(), add, del }
    })
}

const DIFF_LINES = 80

// Diff di un file, caricata al primo clic. I file nuovi non hanno diff: si mostrano le prime righe.
async function toggleDiff($: Dollar, f: GitFile) {
  const now = await read($, diffs)
  if (f.path in now) {
    const { [f.path]: _, ...rest } = now
    return update($, diffs, () => rest)
  }
  const cwd = await $.session.cwd()
  let text: string
  if (f.status === '??') {
    const body = await $.fs.read(`${cwd}/${f.path}`).catch(() => '')
    text = body.split('\n').slice(0, DIFF_LINES).map(l => '+' + l).join('\n')
  } else {
    const r = await $.process.run(['git', 'diff', '--no-color', '-U2', 'HEAD', '--', f.path], { cwd }).catch(() => null)
    text = (r?.stdout ?? '')
      .split('\n')
      .filter(l => !/^(diff --git|index |--- |\+\+\+ )/.test(l))
      .join('\n')
  }
  await update($, diffs, d => ({ ...d, [f.path]: text || '(nessuna riga modificata)' }))
}

// Git e Ykan si caricano in parallelo: ogni sezione compare appena ha i suoi dati.
async function refresh($: Dollar) {
  await Promise.all([refreshGit($), refreshYkan($)])
  await update($, loading, () => false)
}

async function refreshGit($: Dollar) {
  const g = await loadGit($).catch(() => null)
  await update($, git, () => g)
  await update($, diffs, () => ({}))
}

async function refreshYkan($: Dollar) {
  try {
    const p = await detectProject($)
    await update($, project, () => p)
    if (!p) {
      await update($, panel, () => null)
      await update($, error, () => 'Nessun progetto Ykan per questa cartella. Usa /ykan progetto <nome>.')
      return
    }
    const data = JSON.parse(await callYkan($, 'project_panel', { project: p })) as Panel
    await update($, panel, () => data)
    await update($, error, () => null)
    const saved = (await $.store.get(`active:${p}`)) as ActiveCard | undefined
    await update($, active, () => saved ?? null)
    const d = await loadDocs($, data.doc_files)
    await update($, docs, () => d)
  } catch (err) {
    await update($, error, () => msg(err))
  }
}

type Pinned = { plugins?: Record<string, 'all' | string[]>; skills?: string[] } | null

// Come modeMerge nella board: fissi globali + fissi del progetto.
function mergePinned(a: Pinned, b: Pinned) {
  const out: { plugins: Record<string, 'all' | string[]>; skills: string[] } = {
    plugins: {},
    skills: [...new Set([...(a?.skills ?? []), ...(b?.skills ?? [])])],
  }
  for (const src of [a?.plugins, b?.plugins]) {
    for (const [k, v] of Object.entries(src ?? {})) {
      const cur = out.plugins[k]
      out.plugins[k] = v === 'all' || cur === 'all' ? 'all' : [...new Set([...(cur ?? []), ...v])]
    }
  }
  return out
}

async function setMode($: Dollar, modeId: string) {
  const p = await read($, project)
  if (!p) return
  await update($, busy, () => (modeId ? 'applico la modalità…' : 'tolgo la modalità…'))
  try {
    const r = JSON.parse(await callYkan($, 'set_project_mode', { project: p, mode_id: modeId })) as {
      mode: YkanMode | null
      pinned: { global: Pinned; project: Pinned }
      context: string
    }
    const dir = await $.session.cwd()
    if (r.mode) {
      await callBridge($, '/claude/mode/apply', {
        dir, mode: r.mode, pinned: mergePinned(r.pinned.global, r.pinned.project), context: r.context,
      })
      $.ui.toast(`${r.mode.icon} ${r.mode.name} attiva su ${p}: vale dalle sessioni nuove`)
    } else {
      await callBridge($, '/claude/mode/clear', { dir })
      $.ui.toast(`${p}: modalità tolta`)
    }
  } catch (err) {
    $.ui.toast(`Modalità non applicata: ${msg(err)}`)
  }
  await update($, busy, () => null)
  await refresh($)
}

async function setActive($: Dollar, card: ActiveCard | null) {
  const p = card?.project ?? (await read($, project))
  if (p) {
    if (card) await $.store.set(`active:${p}`, card)
    else await $.store.delete(`active:${p}`)
  }
  await update($, active, () => card)
}

async function markDone($: Dollar, id: string) {
  const p = await read($, project)
  try {
    await callYkan($, 'move_task', { id, column: 'Done', ...(p ? { project: p } : {}) })
    $.ui.toast(`#${id} spostata in Done`)
    const a = await read($, active)
    if (a?.id === id) await setActive($, null)
  } catch (err) {
    $.ui.toast(`Ykan: ${msg(err)}`)
  }
  await refresh($)
}

async function openDoc($: Dollar, path: string) {
  const cwd = await $.session.cwd()
  await $.process.run(['explorer.exe', `${cwd}\\${path.replace(/\//g, '\\')}`]).catch(() => undefined)
}

const START_SESSION = 'mcp__ccd_session__start_session'

// Nuova sessione per un lavoro: in Claude Desktop annidata sotto questa (il tool delle sessioni
// collegate), altrimenti dal Bridge (/desktop/new), che la apre in Desktop quando ha finito.
// Ritorna come è partita, per la notifica.
async function startSession($: Dollar, prompt: string, name: string): Promise<'annidata' | 'proposta' | 'bridge'> {
  const tools = await $.tool.list().catch(() => [])
  if (tools.some(t => t.name === START_SESSION)) {
    try {
      const background =
        `Avviata dal pannello Ykan (mod ykan-board) della sessione su questo progetto. ` +
        `Lavora in questa cartella condivisa: niente commit, niente cambi di branch; alla fine riassumi cosa hai fatto.`
      const ask = async (initiation: 'user_asked' | 'own_initiative') => {
        const r = (await $.tool.call({
          tool: START_SESSION,
          initiation,
          context: 'fresh',
          use_worktree: false,
          title: name.slice(0, 58),
          prompt,
          background,
        } as never)) as { deny?: string; isError?: boolean; text?: string; result?: unknown }
        const said = r.deny ?? r.text ?? (typeof r.result === 'string' ? r.result : JSON.stringify(r.result ?? ''))
        return { isOk: !r.deny && !r.isError, said }
      }
      // Il tool risponde senza errore anche quando non avvia niente: conta solo un id di sessione.
      const first = await ask('user_asked')
      if (first.isOk && /local_[0-9a-f-]{8,}|started|avviat/i.test(first.said)) return 'annidata'
      // Desktop avvia da sé solo dopo un messaggio di Yuri; dopo un evento automatico permette
      // solo di proporla: una scheda "New task" annidata che Yuri avvia con un clic.
      if (/only on the user's own words|propose/i.test(first.said)) {
        const second = await ask('own_initiative')
        if (second.isOk && /task_|propos|card/i.test(second.said)) return 'proposta'
        $.ui.log(`ykan-board: proposta non creata: ${second.said.slice(0, 500)}`)
      }
      $.ui.log(`ykan-board: sessione annidata non avviata: ${first.said.slice(0, 500)}`)
      $.ui.toast(`Sessione annidata rifiutata da Desktop, uso il Bridge: ${first.said.slice(0, 160)}`)
    } catch (err) {
      $.ui.log(`ykan-board: sessione annidata non avviata: ${msg(err)}`)
    }
  }
  const dir = await $.session.cwd()
  await callBridge($, '/desktop/new', { dir, prompt, name })
  return 'bridge'
}

const startedText = (how: 'annidata' | 'proposta' | 'bridge') =>
  how === 'annidata' ? 'sessione annidata avviata qui sotto'
    : how === 'proposta' ? 'proposta come scheda «New task» qui sotto: cliccala per avviarla'
    : 'sessione avviata dal Bridge: si apre in Claude Desktop quando ha finito'

// ▶ e Aggiorna non partono subito: chiedono conferma nel riquadro sopra la chat.
async function startTask($: Dollar, t: YkanTask) {
  await update($, pending, () => ({ kind: 'task', ref: t.id, label: `#${t.id} ${t.title}` }))
}

async function updateDoc($: Dollar, path: string) {
  await update($, pending, () => ({ kind: 'doc', ref: path, label: `Aggiorna ${path}` }))
}

async function confirmPending($: Dollar) {
  const p = await read($, pending)
  await update($, pending, () => null)
  if (!p) return
  if (p.kind === 'doc') return runDoc($, p.ref)
  const t = (await read($, panel))?.cards.find(c => c.id === p.ref)
  if (t) await runTask($, t)
  else $.ui.toast(`Card #${p.ref} non trovata`)
}

// La card passa a una sessione nuova e va in In Progress.
async function runTask($: Dollar, t: YkanTask) {
  const p = await read($, project)
  const pn = await read($, panel)
  const version = pn?.versions.find(v => v.id === t.version_id)?.name
  const mode = pn?.modes.find(m => m.id === pn.mode_id)
  const parts = [
    `Lavora sulla card Ykan #${t.id} «${t.title}» del progetto ${p}${version ? `, versione ${version}` : ''}.`,
    t.description && `Descrizione:\n${t.description}`,
    t.acceptance.length > 0 && `Criteri di accettazione:\n${t.acceptance.map(x => `- ${String(x)}`).join('\n')}`,
    t.depends_on.length > 0 && `Dipende da: ${t.depends_on.map(String).join(', ')}`,
    mode && `Modalità di lavoro: ${mode.name} — ${mode.description}`,
    'Se ti serve il testo completo usa get_task. Non fare commit: alla fine riassumi cosa hai fatto e cosa resta da provare.',
  ]
  try {
    const how = await startSession($, parts.filter(Boolean).join('\n\n'), `#${t.id} ${t.title}`)
    await callYkan($, 'move_task', { id: t.id, column: 'In Progress', ...(p ? { project: p } : {}) }).catch(() => undefined)
    $.ui.toast(`▶ #${t.id}: ${startedText(how)}`)
  } catch (err) {
    $.ui.toast(`Sessione non avviata: ${msg(err)}`)
  }
  await refresh($)
}

// Come il menu 📚 della board: la skill ykan-docs per i quattro documenti suoi, un prompt libero per gli altri.
const DOC_KIND: Record<string, string> = {
  'documentazione.md': 'documentazione', 'struttura.md': 'struttura', 'changelog.md': 'changelog', 'readme.md': 'readme',
}

async function runDoc($: Dollar, path: string) {
  const kind = DOC_KIND[path.toLowerCase()]
  const prompt = kind
    ? `Usa la skill ykan-docs con argomento "${kind}": crea o aggiorna ${path} del progetto in questa cartella leggendo il codice. Non fare commit.`
    : `Aggiorna il file ${path} del progetto in questa cartella perché corrisponda al codice attuale: leggi il codice, cambia solo ciò che è superato, mantieni stile e struttura del file. Non fare commit.`
  try {
    const how = await startSession($, prompt, `Aggiorna ${path}`)
    $.ui.toast(`📚 ${path}: ${startedText(how)}`)
  } catch (err) {
    $.ui.toast(`Aggiornamento non avviato: ${msg(err)}`)
  }
}

const isDone = (t: YkanTask) => /done/i.test(t.column)

function ago(ms: number): string {
  const d = Math.floor((Date.now() - ms) / 86_400_000)
  return d <= 0 ? 'oggi' : d === 1 ? 'ieri' : `${d}g fa`
}

// ---- Grafica: come il pannello di sinistra di Claude Desktop (sezioni chiudibili, dato a destra) ----

type Els = ReturnType<EngineInterface['ui']['resolve']>

const ICON = 20
const FONT = 'font-family="system-ui, -apple-system, Segoe UI, sans-serif"'
const ACTIVE = 'userMessageBackground'
const LIT = 'rgba(128, 128, 128, 0.14)'

/** Colori [tema chiaro, tema scuro]. */
const DOT: Record<string, readonly [string, string]> = {
  high: ['#D14343', '#F07070'],
  medium: ['#BA7517', '#EF9F27'],
  low: ['#B4B2A9', '#5F5E5A'],
  ok: ['#3B8A4F', '#6CC584'],
  stale: ['#BA7517', '#EF9F27'],
  missing: ['#D14343', '#F07070'],
}
const TERM: Record<string, string> = { high: 'error', medium: 'warning', low: 'inactive', ok: 'success', stale: 'warning', missing: 'error' }

const canHover = (surface: string) => surface === 'desktop' || surface === 'vscode'
const fillOf = (surface: string, isSelected: boolean) =>
  isSelected ? { backgroundColor: ACTIVE } : canHover(surface) ? { backgroundColor: 'transparent', hover: { backgroundColor: LIT } } : {}
const quietOf = (surface: string) => (canHover(surface) ? { hover: { backgroundColor: 'transparent' } } : {})
const onHoverOnly = (surface: string) => (canHover(surface) ? ({ display: 'none', hover: { display: 'flex' } } as const) : {})

const dotSvg = (kind: string, ring = false) => {
  const [light, dark] = DOT[kind] ?? ['#B4B2A9', '#5F5E5A']
  const paint = ring ? 'fill:none;stroke:' : 'fill:'
  return (
    `<svg xmlns="http://www.w3.org/2000/svg" width="12" height="${ICON}" viewBox="0 0 12 ${ICON}">` +
    `<style>.d{${paint}${light}}@media (prefers-color-scheme: dark){.d{${paint}${dark}}}</style>` +
    `<circle class="d" cx="6" cy="10" r="${ring ? 3.25 : 4}" stroke-width="1.5"/></svg>`
  )
}

const pillSvg = (text: string) => {
  const width = Math.max(18, 12 + text.length * 6)
  return {
    width,
    source:
      `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${ICON}" viewBox="0 0 ${width} ${ICON}">` +
      '<style>.p{fill:#FAEEDA}.n{fill:#633806}@media (prefers-color-scheme: dark){.p{fill:#633806}.n{fill:#FAC775}}</style>' +
      `<rect class="p" x="0" y="3" width="${width}" height="14" rx="7"/>` +
      `<text class="n" x="${width / 2}" y="10.5" font-size="9.5" font-weight="600" ${FONT} text-anchor="middle" dominant-baseline="central">${text}</text></svg>`,
  }
}

function dotOf(els: Els, surface: string, kind: string, alt: string, ring = false) {
  const { Text } = els
  if (surface !== 'terminal' && 'Svg' in els) {
    const { Svg } = els
    return <Svg source={dotSvg(kind, ring)} alt={alt} width={12} height={ICON} />
  }
  return <Text color={TERM[kind] ?? 'inactive'}>{ring ? '○' : '●'}</Text>
}

function pillOf(els: Els, surface: string, text: string) {
  const { Text } = els
  if (surface !== 'terminal' && 'Svg' in els) {
    const { Svg } = els
    const { source, width } = pillSvg(text)
    return <Svg source={source} alt={text} width={width} height={ICON} />
  }
  return <Text color="warning">{text}</Text>
}

const PRIO_LABEL: Record<string, string> = { high: 'Priorità alta', medium: 'Priorità media', low: 'Priorità bassa' }

export const register: Register = on => {
  on('session.start', async ($, e, next) => {
    // Prima il pannello (vuoto, con "caricamento…"), poi i dati.
    await $.ui.open({ id: PANE, title: TITLE })
    void refresh($)
    $.clock.every(60_000, () => void refresh($))
    await $.command.register({
      name: 'ykan',
      description: 'Pannello Ykan del progetto (args: progetto <nome> | auto)',
    })

    return next(e)
  })

  on('command.run', { command: 'ykan' }, async ($, e) => {
    const cwd = await $.session.cwd()
    const [sub, ...rest] = e.args.trim().split(/\s+/)
    const val = rest.join(' ')
    if (sub === 'progetto' && val) await $.store.set(`proj:${cwd}`, val)
    if (sub === 'auto') await $.store.delete(`proj:${cwd}`)
    await refresh($)
    await $.ui.open({ id: PANE, title: TITLE })
    const p = await read($, project)

    return { text: p ? `Pannello Ykan aperto: ${p}` : 'Pannello Ykan aperto (nessun progetto collegato).' }
  })

  // La card attiva (con criteri e versione) e la modalità finiscono nel contesto di Claude.
  on('prompt.compose', async ($, e, next) => {
    const out = await next(e)
    const a = await read($, active)
    const pn = await read($, panel)
    if (!a || !pn) return out
    const card = pn.cards.find(c => c.id === a.id)
    const version = pn.versions.find(v => v.id === card?.version_id)?.name
    const mode = pn.modes.find(m => m.id === pn.mode_id)
    const lines = [
      `# Card Ykan attiva`,
      `Stai lavorando sulla card #${a.id} «${a.title}» del progetto ${a.project}${version ? `, versione ${version}` : ''}${card ? `, colonna ${card.column}` : ''}.`,
    ]
    if (mode) lines.push(`Modalità di lavoro del progetto: ${mode.icon} ${mode.name} — ${mode.description}`)
    if (card?.description) lines.push(`Descrizione: ${card.description}`)
    if (card?.acceptance.length) lines.push(`Criteri di accettazione:\n${card.acceptance.map(x => `- ${String(x)}`).join('\n')}`)
    if (card?.depends_on.length) lines.push(`Dipende da: ${card.depends_on.map(String).join(', ')}`)
    lines.push('Quando la card è finita, dillo a Yuri: la sposta lui in Done dal pannello Ykan.')

    return { sections: [...out.sections, { id: 'ykan-board:active-card', text: lines.join('\n'), scope: 'session' }] }
  })

  on('ui.render', { component: 'Pane', requestId: PANE }, async ($, e) => {
    const els = $.ui.resolve(e)
    const { Box, Text, Button } = els
    const Select = 'Select' in els ? els.Select : undefined
    const p = await read($, project)
    const err = await read($, error)
    const pn = await read($, panel)
    const a = await read($, active)
    const opened = await read($, open)
    const d = await read($, docs)
    const g = await read($, git)
    const shownDiffs = await read($, diffs)
    const isLoading = await read($, loading)
    const wait = (key: string, title: string) => (
      <Box key={`wait-${key}`} flexDirection="row" columnGap={1} marginTop={1}>
        <Box flexGrow={1}>
          <Text bold>{title}</Text>
        </Box>
        <Text dimColor>caricamento…</Text>
      </Box>
    )
    const working = await read($, busy)
    const width = e.props.bodyColumns ?? 40
    const cut = (s: string, room: number) => (s.length > room ? s.slice(0, Math.max(1, room - 1)) + '…' : s)
    const openCards = (pn?.cards ?? []).filter(t => !isDone(t))
    const quiet = quietOf(e.surface)
    const hoverOnly = onHoverOnly(e.surface)
    const isOpen = (key: string, byDefault: boolean) => opened[key] ?? byDefault
    const toggle = (key: string, now: boolean) => update($, open, o => ({ ...o, [key]: !now }))

    // Intestazione di sezione: titolo ▸/▾ a sinistra, riassunto in grigio a destra.
    const section = (key: string, title: string, summary: string, byDefault: boolean) => {
      const now = isOpen(key, byDefault)
      return (
        <Box key={`h-${key}`} flexDirection="row" alignItems="center" columnGap={1} marginTop={1} {...fillOf(e.surface, false)}>
          <Box flexGrow={1} flexShrink={1}>
            <Button key={`hb-${key}`} plain {...quiet} onPress={() => toggle(key, now)}>
              <Text bold>{title}</Text> <Text dimColor>{now ? '▾' : '▸'}</Text>
            </Button>
          </Box>
          <Text dimColor tabular>{summary}</Text>
        </Box>
      )
    }

    // Clic sul titolo: la card si apre in loco con descrizione, criteri e azioni.
    const cardRow = (t: YkanTask) => {
      const isActive = a?.id === t.id
      const key = `card:${t.id}`
      const isExpanded = isOpen(key, false)
      return (
        <Box key={`card-${t.id}`} flexDirection="column">
          <Box key={`row-${t.id}`} flexDirection="row" alignItems="center" columnGap={1} paddingLeft={2} {...fillOf(e.surface, isActive || isExpanded)}>
            {dotOf(els, e.surface, t.priority, PRIO_LABEL[t.priority] ?? t.priority)}
            <Box flexGrow={1} flexShrink={1}>
              <Button key={`exp-${t.id}`} plain {...quiet} onPress={() => toggle(key, isExpanded)}>
                {isActive || isExpanded ? <Text bold>{cut(t.title, width - 22)}</Text> : cut(t.title, width - 22)}
              </Button>
            </Box>
            <Box flexDirection="row" columnGap={1} {...hoverOnly}>
              <Button key={`play-${t.id}`} plain dimColor label="▶" onPress={() => startTask($, t)} />
              <Button key={`done-${t.id}`} plain dimColor label="✓" onPress={() => markDone($, t.id)} />
            </Box>
            <Text dimColor tabular>{isActive ? 'attiva' : `#${t.id}`}</Text>
          </Box>
          {isExpanded && (
            <Box key={`det-${t.id}`} flexDirection="column" paddingLeft={5} paddingRight={1} marginBottom={1}>
              <Text dimColor>
                #{t.id} · {t.column} · {PRIO_LABEL[t.priority] ?? t.priority}
              </Text>
              {t.description ? <Text>{t.description}</Text> : <Text dimColor>Nessuna descrizione.</Text>}
              {t.acceptance.length > 0 && (
                <Box key={`acc-${t.id}`} flexDirection="column" marginTop={1}>
                  <Text bold>Criteri di accettazione</Text>
                  {t.acceptance.map((x, i) => (
                    <Text key={`acc-${t.id}-${i}`}>☐ {String(x)}</Text>
                  ))}
                </Box>
              )}
              {t.depends_on.length > 0 && <Text dimColor>Dipende da: {t.depends_on.map(String).join(', ')}</Text>}
              <Box key={`btns-${t.id}`} flexDirection="row" columnGap={1} marginTop={1}>
                <Button key={`go-${t.id}`} variant="primary" label="▶ Avvia sessione" onPress={() => startTask($, t)} />
                <Button
                  key={`act-${t.id}`}
                  label={isActive ? 'Disattiva' : 'Attiva qui'}
                  onPress={() => setActive($, isActive ? null : { id: t.id, title: t.title, project: p ?? '' })}
                />
                <Button key={`fin-${t.id}`} label="✓ Done" onPress={() => markDone($, t.id)} />
              </Box>
            </Box>
          )}
        </Box>
      )
    }

    const versionBlock = (v: { id: string; name: string }, i: number) => {
      const list = openCards.filter(t => t.version_id === v.id)
      const key = `ver:${v.id}`
      const now = isOpen(key, i === 0)
      return (
        <Box key={`ver-${v.id}`} flexDirection="column">
          <Box key={`vrow-${v.id}`} flexDirection="row" alignItems="center" columnGap={1} {...fillOf(e.surface, false)}>
            <Box flexGrow={1} flexShrink={1}>
              <Button key={`vbtn-${v.id}`} plain {...quiet} onPress={() => toggle(key, now)}>
                <Text dimColor>{now ? '▾' : '▸'}</Text> {v.name}
              </Button>
            </Box>
            {i === 0 && pillOf(els, e.surface, 'attuale')}
            <Text dimColor tabular>{String(list.length)}</Text>
          </Box>
          {now && list.map(cardRow)}
          {now && list.length === 0 && (
            <Box key={`vempty-${v.id}`} paddingLeft={2}>
              <Text dimColor>nessuna card aperta</Text>
            </Box>
          )}
        </Box>
      )
    }

    const docKind = (f: DocFile) => (!f.exists ? 'missing' : f.isStale ? 'stale' : 'ok')
    const staleCount = d.filter(f => !f.exists || f.isStale).length
    // Un progetto senza versioni vive nella versione attuale, implicita: le card hanno version_id vuoto.
    const versions = pn && pn.versions.length > 0 ? pn.versions : [{ id: '', name: 'Attuale' }]
    const current = pn?.versions[0]

    return (
      <Box flexDirection="column">
        {pn && Select && (
          <Box flexDirection="row" alignItems="center" columnGap={1}>
            <Text dimColor>Modalità</Text>
            <Select
              key="mode"
              value={pn.mode_id}
              options={[
                { value: '', label: '— nessuna —' },
                ...pn.modes.map(m => ({ value: m.id, label: `${m.icon} ${m.name}` })),
              ]}
              onSelect={(value: string) => setMode($, value)}
            />
            {working && <Text dimColor>{working}</Text>}
          </Box>
        )}

        <Box flexDirection="row" alignItems="center" columnGap={1} marginTop={1}>
          <Box flexGrow={1} flexShrink={1}>
            <Text bold>{p ?? '—'}</Text>
          </Box>
          <Button key="refresh" plain dimColor label="↻" onPress={() => refresh($)} />
        </Box>
        {err && <Text color="error">{err}</Text>}

        {!pn && !err && isLoading && wait('cards', 'Task')}
        {!pn && !err && isLoading && wait('docs', 'Documentazione')}
        {pn && section('cards', 'Task', current ? `${current.name}: ${openCards.filter(t => t.version_id === current.id).length} aperte · ${openCards.length} in tutto` : `${openCards.length} aperte`, true)}
        {pn && isOpen('cards', true) && versions.map(versionBlock)}

        {d.length > 0 && section('docs', 'Documentazione', staleCount ? `${staleCount} da aggiornare` : 'aggiornata', true)}
        {d.length > 0 &&
          isOpen('docs', true) &&
          d.map(f => (
            <Box key={`drow-${f.path}`} flexDirection="row" alignItems="center" columnGap={1} paddingLeft={2} {...fillOf(e.surface, false)}>
              {dotOf(els, e.surface, docKind(f), f.exists ? (f.isStale ? 'Indietro rispetto al codice' : 'Aggiornata') : 'Manca')}
              <Box flexGrow={1} flexShrink={1}>
                <Button key={`doc-${f.path}`} plain {...quiet} onPress={() => f.exists && openDoc($, f.path)}>
                  {cut(f.path, width - 24)}
                </Button>
              </Box>
              <Box flexDirection="row" {...onHoverOnly(e.surface)}>
                <Button key={`upd-${f.path}`} plain dimColor label={f.exists ? '↻ Aggiorna' : '+ Crea'} onPress={() => updateDoc($, f.path)} />
              </Box>
              <Text dimColor tabular>{!f.exists ? 'manca' : f.mtimeMs ? ago(f.mtimeMs) : 'c\'è'}</Text>
            </Box>
          ))}

        {!g && isLoading && wait('git', 'Git')}
        {g && section('git', 'Git',g.length ? `${g.length} da committare` : 'tutto committato', true)}
        {g &&
          isOpen('git', true) &&
          g.map(f => {
            const shown = shownDiffs[f.path]
            return (
              <Box key={`git-${f.path}`} flexDirection="column">
                <Box flexDirection="row" alignItems="center" columnGap={1} paddingLeft={2} {...fillOf(e.surface, shown !== undefined)}>
                  <Text dimColor>{shown !== undefined ? '▾' : '▸'}</Text>
                  <Box flexGrow={1} flexShrink={1}>
                    <Button key={`gbtn-${f.path}`} plain {...quiet} onPress={() => toggleDiff($, f)}>
                      {cut(f.path, width - 20)}
                    </Button>
                  </Box>
                  {f.status === '??' ? (
                    <Text color="success">nuovo</Text>
                  ) : (
                    <Text tabular>
                      <Text color="success">+{f.add}</Text> <Text color="error">-{f.del}</Text>
                    </Text>
                  )}
                </Box>
                {shown !== undefined && (
                  <Box key={`gdiff-${f.path}`} flexDirection="column" paddingLeft={4}>
                    {shown
                      .split('\n')
                      .slice(0, DIFF_LINES)
                      .map((l, i) => (
                        <Text
                          key={`gl-${f.path}-${i}`}
                          color={l.startsWith('+') ? 'success' : l.startsWith('-') ? 'error' : undefined}
                          dimColor={l.startsWith('@@') || (!l.startsWith('+') && !l.startsWith('-'))}
                        >
                          {cut(l || ' ', width - 4)}
                        </Text>
                      ))}
                    {shown.split('\n').length > DIFF_LINES && <Text dimColor>… altre righe</Text>}
                  </Box>
                )}
              </Box>
            )
          })}
      </Box>
    )
  })

  on('ui.render', { component: 'AbovePrompt' }, async ($, e, next) => {
    if (e.props.hasSurvey) return next(e)
    const ask = await read($, pending)
    const a = await read($, active)
    const { Box, Text, Button } = $.ui.resolve(e)

    if (ask) {
      return (
        <Box flexDirection="row" alignItems="center" columnGap={1}>
          <Text>🚀 Avviare una sessione annidata per</Text>
          <Text bold>{ask.label}</Text>
          <Text>?</Text>
          <Button key="ask-yes" variant="primary" label="Sì" onPress={() => confirmPending($)} />
          <Button key="ask-no" label="No" onPress={() => update($, pending, () => null)} />
        </Box>
      )
    }
    if (!a) return next(e)

    return (
      <Box>
        <Text>🟡 </Text>
        <Text bold>#{a.id}</Text>
        <Text> {a.title} </Text>
        <Text dimColor>— {a.project} </Text>
        <Button key="band-done" label="✓ Fatto" onPress={() => markDone($, a.id)} />
        <Button key="band-clear" label="✕" onPress={() => setActive($, null)} />
      </Box>
    )
  })
}
