# Ykan Stand-alone per Windows — brief di progetto

> Scritto il 2026-12-02 a partire da `main` @ `9d3d01c` (board 2.2.x, Bridge 0.9.18).
> Destinatario: Claude Code sul PC dell'ufficio. Leggi prima `DOCUMENTAZIONE.md` e `STRUTTURA.md`, poi questo file.

---

## 1. Obiettivo

Un **solo programma Windows** che gira sul PC dell'ufficio **senza l'hub online** (`ykan.portale3d.it`, OVH, MySQL, login Google):

1. Doppio click su un `.exe` → compare l'icona **Y nella tray**.
2. Dalla tray si apre la **finestra di Ykan** (app desktop, non una scheda del browser).
3. Nella finestra: **Kanban** completo (progetti, righe versione, card, archivio, dashboard) e il **pannello Claude** (Contesto, Modalità, skill, plugin, memoria, Connettori/Code Mode, sessioni, terminale) che gestisce **Claude Code installato in locale**.
4. Dati solo sul PC.

## 2. Decisioni già prese (con Yuri)

| Tema | Scelta |
|---|---|
| Piattaforma | **.NET 10**, Windows x64. In ufficio c'è **DevExpress** (ultima versione, con licenza): usalo dove conviene |
| Architettura | **Ibrido a tappe**: un exe .NET fa tray, finestra **WebView2** e server locale **ASP.NET Core**; l'API PHP della board si riscrive in C#; la pagina HTML/JS/CSS di oggi resta; il Bridge Node all'inizio lo lancia l'exe, poi si porta in C# a pezzi |
| Finestra | App .NET con **WebView2** (niente Edge `--app`, niente artefatti claude.ai) |
| Vincoli del PC | Nessuno noto: Claude Code già installato e funzionante, admin disponibile, rete normale |
| Funzioni da tenere | Kanban e le funzioni "simpatiche" (dashboard, archivio, temi, PM, Git locale, terminale, sessioni, modalità, contesto, Code Mode, documenti 📚), **funzioni AI della board**, **mod `claude-mod/ykan-board` + MCP** puntati sul PC |
| Funzioni da togliere | Login Google, MySQL, PC collegati/relay/profili/biglietti, aggiornamento automatico dall'hub, WhatsApp, Gmail, Google Tasks, estensione Chrome, badge consumo, Skanno |

## 3. Com'è fatto oggi (in breve)

| Pezzo | File | Righe | Cosa fa |
|---|---|---|---|
| Board | `_Ykan.php` | ~14.600 | PHP 1–~3.800 (storage, login, relay, **API** `match($action)`), poi HTML+CSS (~3.800–5.550) e JS vanilla (~5.550–fine) |
| Bridge | `bridge/bridge-server.js` | ~4.400 | Node 22 su `127.0.0.1:51820`: `~/.claude`, sessioni, git, PTY (node-pty + ws), modalità, Code Mode, provider AI |
| Code Mode | `bridge/codemode-mcp.js` | 163 | server MCP stdio (search/execute/modalita), nessuna dipendenza |
| Tray | `bridge/tray.ps1` | 141 | PowerShell/WinForms: avvia l'exe del Bridge, menu Aggiorna/Riavvia/Log |
| MCP | `mcp.php` | ~1.430 | JSON-RPC: task, file, DB, mail, memoria (legge `_Ykan_data.json` o MySQL) |
| Mod Claude Code | `claude-mod/ykan-board/` | ~800 | pannello in Claude Code; chiama `{server}/mcp.php` con il token di `~/.ykan-bridge-link.json` |

**Dati**: in modalità locale tutto è in `_Ykan_data.json` (formato in `STRUTTURA.md` → "Struttura dati"). È lo **stesso formato** della riga MySQL online: per partire basta esportare la board online (Export JSON) e metterla come file dati.

### Punti in cui il codice dipende dall'hub (da cambiare)
- `bridge-server.js:38` → `ALLOWED_ORIGINS = ['https://ykan.portale3d.it']` (+ env `YKAN_BRIDGE_ORIGINS`). La nuova origine sarà quella del server locale (es. `http://127.0.0.1:51821`) o quella virtuale di WebView2.
- `bridge-server.js` sezioni collegamento/profili/relay/heartbeat (~45–330) e `selfUpdate` (~351): spegnere.
- `bridge/tray.ps1` usa `Origin: https://ykan.portale3d.it` per `/update`: la tray passa al .NET.
- `_Ykan.php`: JS `BRIDGE_URL = 'http://127.0.0.1:51820'` (~9378), `bridgeFetch` con relay `?api=bridge_relay` (~9391), `ws://127.0.0.1:51820/pty` (~9845), link `127.0.0.1:51820/profiles` in Settings.
- `_Ykan.php` riga ~4889: icone **Tabler** da CDN jsdelivr → copiarle in locale. xterm è già servito dal Bridge (`/vendor/...`).
- `claude-mod/ykan-board/hooks/register.tsx:8` → `DEFAULT_SERVER = 'https://ykan.portale3d.it'`; legge `~/.ykan-bridge-link.json` e manda `X-Ykan-Key`.
- `mcp.php` richiede `MCP_SECRET` nel `.env` o MySQL.
- Link fissi a `portale3d.it` (Skanno, ~6331; testo dell'estensione ~5594).

## 4. Architettura di arrivo

```
YkanDesktop.exe (.NET 10, single-file, x64)
├─ Tray (NotifyIcon WinForms o DevExpress)          menu: Apri Ykan · Riavvia servizi · Log · Esci
├─ Finestra WebView2 → http://127.0.0.1:51821/      (o host virtuale https://ykan.local)
├─ Kestrel (ASP.NET Core minimal API) 127.0.0.1:51821
│   ├─ GET  /                → index.html (estratto da _Ykan.php, boardData iniettato)
│   ├─ POST /?api={action}   → API della board in C# (stesso contratto JSON del PHP)
│   ├─ /assets/...           → tabler-icons, xterm, temi (wwwroot, embedded)
│   └─ POST /mcp             → MCP HTTP (task/progetti) per mod e sessioni Claude
├─ Storage: %APPDATA%\Ykan\ykan-data.json  (+ backup ruotati)
└─ Processo figlio (fase 1–2): node bridge-server.js su 127.0.0.1:51820
     → nelle fasi successive le rotte passano in C# una alla volta
```

**Regola d'oro**: il **frontend non si tocca**, a parte la configurazione (URL di Bridge e API e asset locali). Il backend C# risponde **esattamente** con gli stessi JSON del PHP (`{ success, ... }`), così ogni funzione JS continua a funzionare.

### Dove usare DevExpress
- **Sì**: la tray e il menu (skin coerente), una finestra "Impostazioni servizi/Log" nativa, eventuali dialog nativi (scelta cartella del progetto, invece del `prompt` del browser).
- **Più avanti, se vale la pena**: viste native affiancate (es. una griglia DevExpress per l'archivio o il report delle ore).
- **No** nella prima versione: rifare il Kanban in DevExpress. Sono settimane di lavoro e si perderebbero le funzioni JS già pronte (drag&drop tra righe versione, menu contestuali, modali).

## 5. Piano a tappe

Ogni tappa termina con qualcosa che si può usare e provare. Committa sul branch `standalone-windows` a ogni tappa.

### Tappa 0 — Preparazione (mezza giornata)
- Soluzione `standalone/YkanDesktop.sln` dentro il repo (cartella nuova, non toccare i file online).
- Progetto `YkanDesktop` (net10.0-windows, WinForms abilitato per la tray, `Microsoft.Web.WebView2`, `Microsoft.AspNetCore.App` framework reference).
- Esporta la board online (Settings → Export JSON) → `ykan-data.json` di prova.

### Tappa 1 — Guscio funzionante con PHP *temporaneo* (1 giorno)
Serve a vedere subito tutto in piedi, prima di riscrivere.
- Tray .NET con icona Y verde/rossa (copia il disegno da `tray.ps1`), mutex a istanza unica.
- Avvia come figli: `php -S 127.0.0.1:51821 -t <repo>` (PHP portatile) e `node bridge/bridge-server.js` con `YKAN_BRIDGE_ORIGINS=http://127.0.0.1:51821`.
- Finestra WebView2 su `http://127.0.0.1:51821/_Ykan.php`. Chiudere la finestra la nasconde e l'app resta nella tray.
- Job Object di Windows per uccidere i figli quando l'app esce (anche in crash).
✅ Prova: dalla tray apri Ykan, sposti una card, apri un terminale, cambi una modalità.

### Tappa 2 — API della board in C# (il grosso, 3–5 giorni)
- Estrai HTML+CSS+JS da `_Ykan.php` in `wwwroot/index.html` (+ eventualmente `app.js`/`app.css`). I ~40 tag `<?php`/`<?=` nella parte HTML diventano segnaposto riempiti dal server (soprattutto `boardData`, `YKAN_USER`, config). Script di estrazione ripetibile (`tools/extract-frontend`), così si può riallineare quando la board online cambia.
- `BoardStore`: carica/salva JSON con lock, scrittura atomica (tmp + rename) e backup ruotati (`.ykan-bak`).
- Porta le **75 action** di `match($action)` + quelle fuori dal match (`activity_feed`, `storage_info`, ecc.). Priorità:
  1. **Kanban**: `get_data`, `save_config`, `add/update/delete/reorder_column(s)`, `add/update/delete/reorder_swimlane(s)`, `version_op`, `migrate_version_labels`, `add/update/move/archive/restore/delete_card`, `add/update/delete_label`, `save_work_modes`, `save_theme`, `delete_theme`, `list_project_files`, `get_summary`, `complete_task`, `move_task`, `burndown_data`, `scan_todos`, `loose_ends`, `link_session`, `session_state`.
  2. **PM**: `pm_list`, `pm_read`, `pm_prd`, `pm_epic`, `pm_breakdown`. **Loop**: `loops_get`, `loop_create`, `loop_set`, `loop_reset`.
  3. **AI**: `ai_status`, `ai_categorize`, `ai_suggest_mode`, `ai_estimate`, `ai_standup`, `analyze_project`, `verify_task`, `gemini_analyze`, `claude_news`, `claude_execute` (+ sotto-tool `list_files/read_file/edit_file/write_file/search_files/complete_task`), `claude_status` → `HttpClient` verso Anthropic/Gemini/Groq/OpenAI/Ollama come `ykanAiAsk`/`ykanAiJson` (~933).
  4. **Memoria/routine**: `memory_*`, `routine_save/delete/fire`.
  5. **GitHub** (`github_*`): opzionale, solo se c'è un token.
  6. **Da non portare**: `skanno_*`, `bridge_relay`, login, `storage_info` lato MySQL (risponde sempre "File JSON").
- I numeri brevi delle card (`seq`, `#25`) e le righe versione: copia la logica esatta (`SHORT TASK IDS` ~882, `RIGHE VERSIONE` ~811).
- Test: per ogni action confronta la risposta C# con quella PHP sullo stesso file dati (script che chiama entrambi e fa il diff del JSON).
✅ Prova: spegni PHP; tutto funziona come in tappa 1.

### Tappa 3 — MCP locale + mod Claude Code (1 giorno)
- Endpoint `POST /mcp` in C# con i tool usati dalla mod e dalle sessioni: `list_projects`, `list_tasks`, `get_task`, `add_task`, `move_task`, `complete_task`, `project_panel`, `set_project_mode`, `board_summary`, `add_label`, `set_task_label`. Niente DB/Gmail/file OVH.
- Autenticazione: token casuale generato al primo avvio e salvato in `%APPDATA%\Ykan\local-token`; si accetta solo da `127.0.0.1`.
- Mod `claude-mod/ykan-board`: leggi server e token da un nuovo file `~/.ykan-local.json` (`{ "server": "http://127.0.0.1:51821", "key": "..." }`) se esiste, altrimenti dal link di oggi. **Una sola modifica, compatibile con l'online.**
- Registra l'MCP in Claude Code (`claude mcp add --transport http ykan http://127.0.0.1:51821/mcp --header "X-Ykan-Key: …"`) da un pulsante in Settings.
✅ Prova: in una sessione Claude Code `/ykan` mostra le card del progetto e `move_task` sposta una card visibile nella finestra.

### Tappa 4 — Bridge senza hub (1 giorno, ancora in Node)
- Variabile `YKAN_STANDALONE=1` in `bridge-server.js`: niente profili/link/heartbeat/relay/selfUpdate/WhatsApp; `OPEN_PATHS` invariati; Origin ammessa = quella del server locale.
- Nel frontend: `BRIDGE_URL` dalla config iniettata (non più costante), `bridgeIsRemote()` sempre false, nascondere "PC collegati", "Aggiorna Bridge", WhatsApp, estensione Chrome.
- Icone Tabler e font in `wwwroot` (niente CDN).
- Pacchetto: Node portatile (o l'exe SEA già costruito da `npm run build`) dentro la cartella dell'app.
✅ Prova: con il cavo di rete staccato si apre tutto (tranne AI e GitHub).

### Tappa 5 — Port del Bridge in C# a pezzi (continuo, facoltativo)
Ordine consigliato, dal più facile al più delicato:
1. File e config: `/claude/skills`, `/claude/skill*`, `/claude/plugins`, `/claude/memory*`, `/claude/context*`, `/claude/mode`, `/claude/mcp*`, `/claude/providers`, `/lanes/paths`, `/docs/status`, `/claude/scheduled*`.
2. Sessioni: `/sessions`, `/sessions/search`, `/session`, `/reviews`, `/desktop-archive` (lettura JSONL in `~/.claude/projects`).
3. Git: `/git`, `/git/changes`, `/git/diff`, `/git/init` (via `git.exe`, come oggi).
4. Processi Claude: `/claude/ask`, `/analyze`, `/claude/memory/analyze`, `/claude/skill/split*`, `/desktop/new|resume`, `/rc*`, `/loop/*` (sempre `claude -p` con strumenti minimi, come `runClaudePrint`).
5. Terminale: `/pty` WebSocket con **ConPTY** (es. pacchetto `Pty.Net`/`Quick.PtyNet` o P/Invoke a `CreatePseudoConsole`). È il pezzo più delicato: tienilo in Node finché il resto non è stabile.
6. `codemode-mcp.js` può restare Node (stdio, zero dipendenze) oppure diventare un `YkanDesktop.exe --codemode` stdio.
Quando non resta nulla in Node: niente più processo figlio.

### Tappa 6 — Pacchetto e installazione (mezza giornata)
- `dotnet publish -r win-x64 --self-contained -p:PublishSingleFile=true` + cartella `wwwroot` (o embedded) + (fino alla tappa 5) `bridge/`.
- WebView2 Runtime: su Windows 10/11 aggiornati c'è già; altrimenti bootstrapper Evergreen.
- Avvio automatico: voce in `HKCU\...\Run` da un'opzione nel menu della tray (al posto di `install-autostart.bat`).
- Menu Start (puoi riusare l'idea di `install-startmenu.ps1`).

## 6. Sicurezza (non abbassarla)
- Kestrel ascolta **solo** `127.0.0.1`. Controlla `Origin`/`Host` su ogni POST (difesa da DNS rebinding e da siti che chiamano localhost).
- Scritture solo `POST` + `application/json` (come il Bridge oggi).
- Token locale per MCP e per il Bridge Node (header), mai nell'URL.
- Chiavi AI e GitHub: in `%APPDATA%\Ykan\secrets.json` protetto con **DPAPI** (`ProtectedData`, scope CurrentUser), non nel file dati.
- Commit dalla board: mantieni i blocchi di oggi (`.env`, chiavi, file dati, >5 MB; mai `--force`).

## 7. Trappole note
- `_Ykan.php` è monolitico e cambia spesso online: l'estrazione del frontend deve essere uno **script ripetibile**, non un copia-incolla a mano.
- Gli `api()` del JS usano URL relativi `?api=...`: la pagina va servita alla radice (`/`), altrimenti si rompono.
- Il JS legge `boardData`, `BRIDGE_URL`, `ykanBridges` con attenzione alla TDZ (vedi commento ~5913): inietta le variabili **prima** dello script principale.
- PowerShell 5.1 e JSON con accenti: non servono più se la tray è .NET, ma tienilo a mente per eventuali script.
- Con Node SEA: se nella cartella gira `ykan-bridge.exe` il codice è quello compilato, non `bridge-server.js` (vedi DOCUMENTAZIONE). In sviluppo lancia `node bridge-server.js`.
- `node-pty` è nativo: se resti in Node, la versione di Node portatile deve combaciare con i prebuild.
- Formato date e `seq` delle card: devono restare identici, così il file si può riportare sulla board online.

## 8. Compatibilità con l'online
- Il file dati resta **lo stesso formato**: si può esportare dall'online e reimportare, in tutte e due le direzioni.
- Le modifiche ai file condivisi (`bridge-server.js`, `register.tsx`, frontend) vanno messe dietro un flag o una config, **senza cambiare il comportamento online**.

## 9. Criteri di accettazione (versione 1)
1. Doppio click su `YkanDesktop.exe` → icona Y verde nella tray entro 5 s.
2. "Apri Ykan" → finestra con la board dal file locale; chiudendo la finestra l'app resta nella tray.
3. Card: crea, sposta tra colonne e righe versione, archivia, ripristina. Dati salvati con backup.
4. Pannello Claude: Contesto, Modalità (applicata a `.claude/settings.local.json` del progetto), skill, plugin, Code Mode, sessioni del progetto, terminale con `claude`.
5. Funzioni AI della board con almeno un provider configurato.
6. Mod `ykan-board` e MCP locale funzionanti in una sessione Claude Code.
7. Nessuna richiesta verso `portale3d.it` (verifica con un log delle richieste in uscita).
8. "Esci" dalla tray chiude anche tutti i processi figli.

## 10. Prompt di partenza per Claude Code in ufficio

```
Leggi CLAUDE.md, DOCUMENTAZIONE.md, STRUTTURA.md e STANDALONE_WINDOWS.md.
Crea il branch standalone-windows e lavora per tappe come descritto in STANDALONE_WINDOWS.md
(.NET 10, WebView2, ASP.NET Core minimal API, DevExpress disponibile per tray e dialog nativi).
Parti dalla Tappa 0 e 1; fermati alla fine di ogni tappa, dimmi come provarla e aspetta il mio ok.
Non cambiare il comportamento della versione online: ogni modifica ai file condivisi va dietro un flag o una config.
```
