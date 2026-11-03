export type YkanTask = {
  id: string
  title: string
  column: string
  priority: string
  version_id: string
  description: string
  acceptance: string[]
  depends_on: unknown[]
  epic: unknown
}
export type YkanMode = { id: string; name: string; icon: string; description: string }
export type YkanVersion = { id: string; name: string }
export type DocFile = { path: string; exists: boolean; mtimeMs: number; isStale: boolean }
export type Panel = {
  project: string
  mode_id: string
  modes: YkanMode[]
  versions: YkanVersion[]
  doc_files: string[]
  cards: YkanTask[]
}
export type GitFile = { path: string; status: string; add: number; del: number }
export type PendingStart = { kind: 'task' | 'doc'; ref: string; label: string }
export type ActiveCard = { id: string; title: string; project: string }

declare module 'claude-code' {
  interface PluginState {
    'ykan-board': {
      panel: Shaped<Panel | null>
      docs: Shaped<DocFile[]>
      project: string | null
      error: string | null
      busy: string | null
      active: Shaped<ActiveCard | null>
      open: Shaped<Record<string, boolean>>
      pending: Shaped<PendingStart | null>
      git: Shaped<GitFile[] | null>
      diffs: Shaped<Record<string, string>>
      loading: boolean
    }
  }
}
