import { atom, read, update } from 'claude-code'
import type { EngineInterface, Register } from 'claude-code'

import type { ActiveCard, DocFile, Panel, YkanMode, YkanTask } from '../types'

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
  const entries = await $.fs.list(cwd).catch(() => [])
  return files.map(path => {
    const hit = entries.find(e => e.name.toLowerCase() === path.toLowerCase())
    const mtimeMs = hit?.mtimeMs ?? 0
    return { path, exists: !!hit, mtimeMs, isStale: !!hit && lastCommit - mtimeMs > STALE_MS }
  })
}

async function refresh($: Dollar) {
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

const PRIO: Record<string, string> = { high: '🔴', medium: '🟡', low: '⚪' }
const isDone = (t: YkanTask) => /done/i.test(t.column)

function ago(ms: number): string {
  const d = Math.floor((Date.now() - ms) / 86_400_000)
  return d <= 0 ? 'oggi' : d === 1 ? 'ieri' : `${d}g fa`
}

export const register: Register = on => {
  on('session.start', async ($, e, next) => {
    await $.command.register({
      name: 'ykan',
      description: 'Pannello Ykan del progetto (args: progetto <nome> | auto)',
    })
    void refresh($)
    $.clock.every(60_000, () => void refresh($))
    void $.ui.open({ id: PANE, title: TITLE })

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
    const ui = $.ui.resolve(e)
    const { Box, Text, Button } = ui
    const Select = 'Select' in ui ? ui.Select : undefined
    const p = await read($, project)
    const err = await read($, error)
    const pn = await read($, panel)
    const a = await read($, active)
    const opened = await read($, open)
    const d = await read($, docs)
    const working = await read($, busy)
    const width = e.props.bodyColumns ?? 40
    const cut = (s: string, room: number) => (s.length > room ? s.slice(0, Math.max(1, room - 1)) + '…' : s)
    const openCards = (pn?.cards ?? []).filter(t => !isDone(t))
    const current = pn?.versions[0]

    const row = (t: YkanTask) => (
      <Box key={`row-${t.id}`}>
        <Button
          key={`act-${t.id}`}
          plain
          onPress={() => setActive($, a?.id === t.id ? null : { id: t.id, title: t.title, project: p ?? '' })}
        >
          {a?.id === t.id ? '▶ ' : '  '}
          {PRIO[t.priority] ?? '·'} <Text dimColor>#{t.id}</Text> {cut(t.title, width - 16)}
        </Button>
        <Button key={`done-${t.id}`} plain label=" ✓" onPress={() => markDone($, t.id)} />
      </Box>
    )

    return (
      <Box flexDirection="column">
        {pn && Select && (
          <Box flexDirection="column" marginBottom={1}>
            <Select
              key="mode"
              label="Modalità"
              value={pn.mode_id}
              options={[
                { value: '', label: '— nessuna modalità —' },
                ...pn.modes.map(m => ({ value: m.id, label: `${m.icon} ${m.name}` })),
              ]}
              onSelect={(value: string) => setMode($, value)}
            />
            {working && <Text dimColor>{working}</Text>}
          </Box>
        )}

        <Box>
          <Text bold>{p ?? '—'} </Text>
          {current && <Text dimColor>· {current.name} </Text>}
          <Text dimColor>· {openCards.length} aperte </Text>
          <Button key="refresh" plain label="↻" onPress={() => refresh($)} />
        </Box>
        {err && <Text color="red">{err}</Text>}

        {(pn?.versions ?? []).map((v, i) => {
          const list = openCards.filter(t => t.version_id === v.id)
          const isOpen = opened[v.id] ?? i === 0
          return (
            <Box key={`ver-${v.id}`} flexDirection="column">
              <Button
                key={`vbtn-${v.id}`}
                plain
                onPress={() => update($, open, o => ({ ...o, [v.id]: !isOpen }))}
              >
                {isOpen ? '▾ ' : '▸ '}
                <Text bold>{v.name}</Text>
                {i === 0 ? <Text color="yellow"> attuale</Text> : ''} <Text dimColor>({list.length})</Text>
              </Button>
              {isOpen && list.map(row)}
              {isOpen && list.length === 0 && <Text dimColor>   vuota</Text>}
            </Box>
          )
        })}

        {d.length > 0 && (
          <Box flexDirection="column" marginTop={1}>
            <Text bold>📚 Documentazione</Text>
            {d.map(f => (
              <Button key={`doc-${f.path}`} plain onPress={() => f.exists && openDoc($, f.path)}>
                {f.exists ? (f.isStale ? '⚠ ' : '  ') : '✗ '}
                {cut(f.path, width - 14)} <Text dimColor>{f.exists ? ago(f.mtimeMs) : 'manca'}</Text>
              </Button>
            ))}
          </Box>
        )}

        <Text dimColor>Clic card = attiva · ✓ = Done · ⚠ doc indietro</Text>
      </Box>
    )
  })

  on('ui.render', { component: 'AbovePrompt' }, async ($, e, next) => {
    const a = await read($, active)
    if (!a || e.props.hasSurvey) return next(e)
    const { Box, Text, Button } = $.ui.resolve(e)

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
