# ykan-board — mod di Claude Code

Pannello Ykan accanto alla chat di Claude Code (desktop e terminale):

- **Modalità** del progetto in una select: la cambia sulla board e la applica alla cartella tramite il Bridge (vale dalle sessioni nuove).
- **Card per versione** (V2.0 attuale aperta, le altre chiuse); clic = card attiva, ✓ = Done.
- **Documentazione** del progetto con l'età dei file (⚠ se il codice ha commit più recenti di 30 giorni).
- **Card attiva** sopra il prompt e nel contesto di Claude (descrizione, criteri, dipendenze, modalità).

Parla con `mcp.php` (tool `project_panel`, `set_project_mode`, `list_tasks`, `move_task`) usando il
collegamento del Bridge in `~/.ykan-bridge-link.json`: serve il Bridge collegato all'account.

## Caricarla

Variabile d'ambiente utente, poi sessioni nuove (riavvia Claude Desktop la prima volta):

```
CLAUDE_CODE_PLUGIN_DIRS=C:\Script locali\_Ykan-main\claude-mod\ykan-board
```

Comandi: `/ykan`, `/ykan progetto <nome>` (cartelle che non si riconoscono da sole), `/ykan auto`.

## Controlli

```
claude plugin validate claude-mod/ykan-board
```
