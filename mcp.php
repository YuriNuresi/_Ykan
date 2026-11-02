<?php
/**
 * _Ykan MCP endpoint
 * -----------------------------------------------------------------------------
 * A single-file, remote MCP server (Streamable HTTP, stateless) that lets
 * Claude — from the mobile app or claude.ai in the cloud — manage the _Ykan
 * board AND read/edit files of the projects hosted on the same OVH account.
 *
 * It speaks JSON-RPC 2.0 over HTTP POST, which is exactly what shared hosting
 * (no persistent processes) can serve.
 *
 * ============================================================================
 * SETUP (3 steps)
 * ============================================================================
 * 1. Put this file next to _Ykan.php (same folder, e.g. ykan.portale3d.it/).
 * 2. Set the two constants below:
 *      - MCP_SECRET : a long random string. It IS the password. Treat the whole
 *                     URL as a secret.
 *      - MCP_ROOT   : absolute path to the folder that CONTAINS your projects
 *                     (usually your hosting web root). Every "Folder" you link
 *                     to a swimlane in _Ykan is resolved relative to this.
 * 3. In claude.ai -> Settings -> Connectors -> Add custom connector, paste:
 *      https://ykan.portale3d.it/mcp.php?k=YOUR_SECRET
 *    It then works in the Android app too.
 *
 * SECURITY MODEL
 * --------------
 * - Access is gated by MCP_SECRET (in the URL). Only HTTPS. Keep it out of git.
 * - File tools can ONLY touch folders you explicitly linked to a swimlane in
 *   _Ykan (the "Projects" popup). Nothing outside a linked folder is reachable.
 * - Every write is backed up first (~/.ykan_backups/<folder>/..., outside every site) and logged
 *   (_ykan_mcp_audit.log next to this file).
 * ============================================================================
 */

declare(strict_types=1);

// ============================================================================
// CONFIG  —  loaded from a .env file, NOT hardcoded here.
// Put these two keys in the .env in your hosting root (the folder that CONTAINS
// your project folders, i.e. one level above this file):
//     MCP_SECRET=<a long random string — it is the password>
//     MCP_ROOT=<absolute path that contains your project folders>
// A local .env next to mcp.php (ykan/.env) also works and takes precedence.
// ============================================================================

/** Minimal .env reader: KEY=VALUE per line, ignores comments and blank lines. */
function mcp_load_env(): array {
    $out = [];
    // Search order: next to mcp.php first, then one directory up (hosting root).
    foreach ([__DIR__ . '/.env', dirname(__DIR__) . '/.env'] as $path) {
        if (!is_file($path) || !is_readable($path)) continue;
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = ltrim($line);
            if ($line === '' || $line[0] === '#') continue;
            $eq = strpos($line, '=');
            if ($eq === false) continue;
            $key = trim(substr($line, 0, $eq));
            $val = trim(substr($line, $eq + 1));
            // Strip one layer of surrounding quotes, if present.
            if (strlen($val) >= 2 && ($val[0] === '"' || $val[0] === "'") && substr($val, -1) === $val[0]) {
                $val = substr($val, 1, -1);
            }
            if ($key !== '' && !array_key_exists($key, $out)) $out[$key] = $val; // first file wins
        }
    }
    return $out;
}

$__env = mcp_load_env();
define('MCP_SECRET', (string)($__env['MCP_SECRET'] ?? ''));
define('MCP_ROOT',   (string)($__env['MCP_ROOT']   ?? ''));

const MCP_DATA_FILE = __DIR__ . '/_Ykan_data.json';
const MCP_MAX_READ  = 500_000;   // max bytes returned by read_file
const MCP_MAX_WRITE = 2_000_000; // max bytes accepted by write_file
const MCP_AUDIT_LOG = __DIR__ . '/_ykan_mcp_audit.log';
// Backup FUORI da ogni sito (home OVH, non e' la docroot di nessun dominio): dentro le cartelle
// dei siti Apache serviva le copie (index.php.20260731-...) e addirittura le eseguiva come PHP.
define('MCP_BACKUP_ROOT', dirname(__DIR__) . '/.ykan_backups');
define('MCP_DB_BACKUP_DIR', MCP_BACKUP_ROOT . '/_db');

// DB credentials from root .env (DB_*)
define('MCP_DB_HOST',    (string)($__env['DB_HOST']    ?? ''));
define('MCP_DB_PORT',    (int)   ($__env['DB_PORT']    ?? 3306));
define('MCP_DB_NAME',    (string)($__env['DB_NAME']    ?? ''));
define('MCP_DB_USER',    (string)($__env['DB_USER']    ?? ''));
define('MCP_DB_PASS',    (string)($__env['DB_PASS']    ?? ''));
define('MCP_DB_CHARSET', (string)($__env['DB_CHARSET'] ?? 'utf8mb4'));

// Mail settings
define('MCP_MAIL_TO',   (string)($__env['ADMIN_EMAILS'] ?? 'yurrena@gmail.com'));
define('MCP_MAIL_FROM', (string)($__env['SMTP_FROM']    ?? 'noreply@portale3d.it'));

// OVH API credentials (from .env). Create them once at
// https://www.ovh.com/auth/api/createToken — no setup page needed, just paste.
define('MCP_OVH_ENDPOINT',     (string)($__env['OVH_ENDPOINT']     ?? 'ovh-eu'));
define('MCP_OVH_APP_KEY',      (string)($__env['OVH_APP_KEY']      ?? ''));
define('MCP_OVH_APP_SECRET',   (string)($__env['OVH_APP_SECRET']   ?? ''));
define('MCP_OVH_CONSUMER_KEY', (string)($__env['OVH_CONSUMER_KEY'] ?? ''));

// Gmail (ai.portale3d@gmail.com) — send/read via Gmail API, better inbox
// deliverability than mail() on shared hosting (OVH shared IPs get flagged).
// Reuses the same Google OAuth client already configured for Helios7 sign-in.
// One-time setup: visit gmail_auth.php?k=MCP_SECRET to obtain GMAIL_REFRESH_TOKEN.
define('MCP_GMAIL_CLIENT_ID',     (string)($__env['GOOGLE_CLIENT_ID']     ?? ''));
define('MCP_GMAIL_CLIENT_SECRET', (string)($__env['GOOGLE_CLIENT_SECRET'] ?? ''));
define('MCP_GMAIL_REFRESH_TOKEN', (string)($__env['GMAIL_REFRESH_TOKEN']  ?? ''));
define('MCP_GMAIL_FROM',          (string)($__env['GMAIL_FROM'] ?? 'ai.portale3d@gmail.com'));

// Shared low-level Gmail helpers (gmail_access_token / gmail_api / gmail_send_mail),
// also used by 3d/faro/lib/mailer.php — kept out of the per-project files so the
// OAuth/curl logic lives in exactly one place.
$__gmailMailer = dirname(__DIR__) . '/gmail_mailer.php';
if (is_file($__gmailMailer)) require_once $__gmailMailer;

// ============================================================================
// Boilerplate: headers / CORS / method routing
// ============================================================================
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Mcp-Session-Id, Mcp-Protocol-Version');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Simple info page for humans hitting the URL in a browser (no secret leaked).
if ($method === 'GET' && !isset($_GET['mcp'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'name'      => '_Ykan MCP',
        'transport' => 'streamable-http (stateless JSON-RPC 2.0)',
        'usage'     => 'POST JSON-RPC to this URL with ?k=SECRET. Add as a custom connector in claude.ai.',
        'configured'=> MCP_SECRET !== '' && MCP_ROOT !== '' && is_dir(MCP_ROOT),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// ---- Auth gate ----------------------------------------------------------------
function mcp_provided_secret(): string {
    if (isset($_GET['k'])) return (string)$_GET['k'];
    // OVH toglie l'header Authorization: il Bridge manda la chiave in X-Ykan-Key
    if (!empty($_SERVER['HTTP_X_YKAN_KEY'])) return (string)$_SERVER['HTTP_X_YKAN_KEY'];
    $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (stripos($hdr, 'Bearer ') === 0) return trim(substr($hdr, 7));
    return '';
}

// Stesso archivio di _Ykan.php (file JSON o MySQL, vedi loadData/saveData là).
define('YKAN_LIB', true);
require_once __DIR__ . '/_Ykan.php';

// MCP_SECRET del .env = proprietario (utente 1). In modalità MySQL ogni utente può generare
// una chiave personale da Settings (tabella ykan_mcp_keys): vede solo la propria board.
function mcp_resolve_user(string $key): ?int {
    if ($key === '') return null;
    if (MCP_SECRET !== '' && hash_equals(MCP_SECRET, $key)) return 1;
    if (ykanStorageMode() !== 'mysql') return null;
    $st = ykanDb()->prepare('SELECT user_id FROM ykan_mcp_keys WHERE key_hash = ?');
    $st->execute([hash('sha256', $key)]);
    $uid = $st->fetchColumn();
    if ($uid !== false) return (int)$uid;
    // Token di un PC collegato (Bridge): solo gli strumenti della board, anche per il proprietario.
    // Lo usa la console WhatsApp del Bridge, cosi' non serve una chiave in piu'.
    $st = ykanDb()->prepare('SELECT user_id FROM ykan_bridges WHERE token_hash = ?');
    $st->execute([hash('sha256', $key)]);
    $uid = $st->fetchColumn();
    if ($uid === false) return null;
    $GLOBALS['mcpBoardOnly'] = true;
    return (int)$uid;
}

$__uid = mcp_resolve_user(mcp_provided_secret());
if ($__uid === null) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => MCP_SECRET === '' && ykanStorageMode() !== 'mysql' ? 'server not configured (.env missing MCP_SECRET)' : 'unauthorized']);
    exit;
}
$GLOBALS['ykanUserId'] = $__uid;

// Chi non è il proprietario usa solo gli strumenti della board: niente file, DB, mail, sync.
const MCP_USER_TOOLS = ['list_projects', 'board_summary', 'list_tasks', 'get_task', 'add_task', 'move_task',
    'complete_task', 'add_label', 'set_task_label', 'thread_report', 'memory_snapshot', 'memory_propose',
    'project_panel', 'set_project_mode'];

// Stati di un thread di un Claude Code Project (gli stessi gruppi del pannello Overview).
const MCP_THREAD_STATES = ['working', 'waiting', 'review', 'landing', 'idle', 'resolved', 'failed'];

header('Content-Type: application/json; charset=utf-8');

// ============================================================================
// Data helpers (same on-disk format as _Ykan.php)
// ============================================================================
final class McpError extends Exception {}

function mcp_load(): array {
    return loadData();
}

function mcp_save(array $data): void {
    saveData($data);
}

function mcp_id(string $prefix = 'card'): string {
    return $prefix . '_' . bin2hex(random_bytes(8));
}

// --- Short task ids (#25) ---------------------------------------------------
// Shared with _Ykan.php via the same _Ykan_data.json: every card gets a
// globally-progressive integer 'seq', the next value kept in config.next_seq.

function mcp_max_seq(array $data): int {
    $max = 0;
    foreach (($data['cards'] ?? []) as $c) {
        if (isset($c['seq']) && (int)$c['seq'] > $max) $max = (int)$c['seq'];
    }
    return $max;
}

/** Reserve and return the next short id, initialising the counter if needed. */
function mcp_alloc_seq(array &$data): int {
    if (!isset($data['config']['next_seq'])) {
        $data['config']['next_seq'] = mcp_max_seq($data) + 1;
    }
    $seq = (int)$data['config']['next_seq'];
    $data['config']['next_seq'] = $seq + 1;
    return $seq;
}

/** Give every card missing a 'seq' one. Returns true if anything changed. */
function mcp_ensure_seq(array &$data): bool {
    $changed = false;
    $max = mcp_max_seq($data);
    // (Re)initialise the counter if it is missing, corrupt (<= max), or no card
    // is numbered yet (fresh rollout) — the last case restarts cleanly from #1.
    if (!isset($data['config']['next_seq']) || (int)$data['config']['next_seq'] <= $max || $max === 0) {
        $data['config']['next_seq'] = $max + 1;
        $changed = true;
    }
    foreach (array_keys($data['cards'] ?? []) as $i) {
        if (!isset($data['cards'][$i]['seq']) || !is_int($data['cards'][$i]['seq'])) {
            $data['cards'][$i]['seq'] = mcp_alloc_seq($data);
            $changed = true;
        }
    }
    return $changed;
}

/** Locate an active card by short id (#25 / 25) or title (partial). Returns array index or null. */
function mcp_find_card_index(array $data, string $needle, ?array $filter): ?int {
    $needle = trim($needle);
    $bySeq = preg_match('/^#?(\d+)$/', $needle, $m) ? (int)$m[1] : null;
    foreach (($data['cards'] ?? []) as $i => $c) {
        if (!empty($c['archived'])) continue;
        if ($filter && ($c['swimlane_id'] ?? '') !== $filter['id']) continue;
        if ($bySeq !== null) {
            if ((int)($c['seq'] ?? 0) === $bySeq) return $i;
        } elseif ($needle !== '' && stripos($c['title'], $needle) !== false) {
            return $i;
        }
    }
    return null;
}

function mcp_audit(string $tool, array $info): void {
    $line = date('c') . "\t" . ($_SERVER['REMOTE_ADDR'] ?? '?') . "\t" . $tool
          . "\t" . json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    @file_put_contents(MCP_AUDIT_LOG, $line, FILE_APPEND);
}

// ---- Database (lazy singleton) -------------------------------------------------
function mcp_pdo(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (MCP_DB_HOST === '' || MCP_DB_NAME === '') {
        throw new McpError('Database not configured (DB_HOST / DB_NAME missing from .env).');
    }
    $dsn = 'mysql:host=' . MCP_DB_HOST . ';port=' . MCP_DB_PORT
         . ';dbname=' . MCP_DB_NAME . ';charset=' . MCP_DB_CHARSET;
    $pdo = new PDO($dsn, MCP_DB_USER, MCP_DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    return $pdo;
}

// ---- Mailer (riuso pattern Faro: mail() di PHP) --------------------------------
function mcp_send_mail(string $to, string $subject, string $html): array {
    $subjectEnc = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $headers  = 'From: Ykan <' . MCP_MAIL_FROM . ">\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=utf-8\r\n";
    $ok = @mail($to, $subjectEnc, $html, $headers, '-f' . MCP_MAIL_FROM);
    return [$ok, $ok ? 'inviata con mail()' : 'mail() ha restituito false'];
}

// ---- Gmail (OAuth2 refresh-token flow, ai.portale3d@gmail.com) -----------------
// Low-level token/API calls (gmail_access_token, gmail_api) live in the shared
// gmail_mailer.php required above. These are the thin Ykan-side wrappers.

/** Send an HTML email through Gmail. Throws McpError on failure. Returns the message id. */
function mcp_gmail_send(string $to, string $subject, string $html): string {
    if (!function_exists('gmail_send_mail')) throw new McpError('gmail_mailer.php mancante sul server.');
    [$ok, $info] = gmail_send_mail($to, $subject, $html, 'Ykan AI <' . MCP_GMAIL_FROM . '>',
        MCP_GMAIL_CLIENT_ID, MCP_GMAIL_CLIENT_SECRET, MCP_GMAIL_REFRESH_TOKEN);
    if (!$ok) throw new McpError("Gmail send failed: $info");
    return $info; // message id
}

/** List recent Gmail messages (optionally filtered by a Gmail search query), with metadata. */
function mcp_gmail_list(string $query, int $max): array {
    if (!function_exists('gmail_access_token')) throw new McpError('gmail_mailer.php mancante sul server.');
    if (MCP_GMAIL_CLIENT_ID === '' || MCP_GMAIL_CLIENT_SECRET === '' || MCP_GMAIL_REFRESH_TOKEN === '') {
        throw new McpError('Gmail non configurato: mancano GOOGLE_CLIENT_ID/SECRET o GMAIL_REFRESH_TOKEN in .env.');
    }
    $max = max(1, min(25, $max));
    try {
        $token = gmail_access_token(MCP_GMAIL_CLIENT_ID, MCP_GMAIL_CLIENT_SECRET, MCP_GMAIL_REFRESH_TOKEN);
        $url = 'https://gmail.googleapis.com/gmail/v1/users/me/messages?maxResults=' . $max
             . ($query !== '' ? '&q=' . urlencode($query) : '');
        $list = gmail_api($token, 'GET', $url);
        $out = [];
        foreach (($list['messages'] ?? []) as $m) {
            $msg = gmail_api($token, 'GET', 'https://gmail.googleapis.com/gmail/v1/users/me/messages/' . $m['id']
                . '?format=metadata&metadataHeaders=From&metadataHeaders=Subject&metadataHeaders=Date');
            $headers = array_column($msg['payload']['headers'] ?? [], 'value', 'name');
            $out[] = [
                'id'      => $m['id'],
                'from'    => $headers['From']    ?? '?',
                'subject' => $headers['Subject'] ?? '(nessun oggetto)',
                'date'    => $headers['Date']    ?? '',
                'snippet' => $msg['snippet']     ?? '',
            ];
        }
        return $out;
    } catch (Throwable $e) {
        throw new McpError('Gmail read failed: ' . $e->getMessage());
    }
}

// ---- Swimlane (= project) lookup ---------------------------------------------
function mcp_find_lane(array $data, string $project): ?array {
    $needle = trim(mb_strtolower($project));
    foreach (($data['swimlanes'] ?? []) as $l) {
        if (mb_strtolower($l['name']) === $needle) return $l;
    }
    foreach (($data['swimlanes'] ?? []) as $l) {
        if ($needle !== '' && stripos($l['name'], $needle) !== false) return $l;
    }
    return null;
}

function mcp_project_names(array $data): string {
    return implode(', ', array_map(fn($l) => $l['name'], $data['swimlanes'] ?? []));
}

// ============================================================================
// Filesystem safety (Phase 2)
// ============================================================================

/** Lexically resolve ./ and ../ without touching the filesystem. */
function mcp_canonical(string $path): string {
    $abs = str_starts_with($path, '/');
    $out = [];
    foreach (explode('/', $path) as $p) {
        if ($p === '' || $p === '.') continue;
        if ($p === '..') { array_pop($out); continue; }
        $out[] = $p;
    }
    return ($abs ? '/' : '') . implode('/', $out);
}

/** Resolve the real, on-disk base folder for a linked project (swimlane). */
function mcp_project_dir(array $data, string $project): array {
    $lane = mcp_find_lane($data, $project);
    if (!$lane) {
        throw new McpError("Project '$project' not found. Available: " . mcp_project_names($data));
    }
    $rel = trim((string)($lane['path'] ?? ''));
    if ($rel === '') {
        throw new McpError("Project '{$lane['name']}' has no linked folder. Link one in _Ykan -> Projects.");
    }
    $rootReal = realpath(MCP_ROOT);
    if ($rootReal === false) {
        throw new McpError('MCP_ROOT is not configured correctly on the server.');
    }
    $baseReal = realpath($rootReal . '/' . $rel);
    if ($baseReal === false) {
        throw new McpError("Linked folder for '{$lane['name']}' does not exist on disk: $rel");
    }
    if ($baseReal !== $rootReal && !str_starts_with($baseReal, $rootReal . '/')) {
        throw new McpError('Linked folder escapes MCP_ROOT — refusing.');
    }
    return [$lane, $baseReal];
}

/** Confine a relative path inside a base folder; returns absolute target path. */
function mcp_safe_path(string $baseReal, string $rel): string {
    if (strpos($rel, "\0") !== false) throw new McpError('Invalid path.');
    $rel = ltrim($rel, '/');
    $target = mcp_canonical($baseReal . '/' . $rel);
    if ($target !== $baseReal && !str_starts_with($target, $baseReal . '/')) {
        throw new McpError('Path escapes the project folder.');
    }
    // Defend against symlinks pointing outside, when the target already exists.
    $rp = realpath($target);
    if ($rp !== false && $rp !== $baseReal && !str_starts_with($rp, $baseReal . '/')) {
        throw new McpError('Path escapes the project folder (symlink).');
    }
    return $target;
}

/** Back up an existing file before it is overwritten. */
function mcp_backup(string $baseReal, string $absFile): void {
    if (!is_file($absFile)) return;
    $rel  = ltrim(substr($absFile, strlen($baseReal)), '/');
    $root = realpath(MCP_ROOT) ?: $baseReal;
    $project = ltrim(substr($baseReal, strlen($root)), '/');      // es. "3d/faro", "skanno"
    $dest = MCP_BACKUP_ROOT . '/' . ($project !== '' ? $project . '/' : '') . $rel . '.' . date('Ymd-His');
    @mkdir(dirname($dest), 0775, true);
    @copy($absFile, $dest);
}

// ============================================================================
// TOOLS
// ============================================================================
function mcp_tool_defs(): array {
    $projectArg = ['type' => 'string', 'description' => 'Project name (matches a swimlane in _Ykan).'];
    return [
        // -------- Phase 1: Kanban --------
        [
            'name' => 'project_panel',
            'description' => 'Everything about one project as JSON, for a side panel: active work mode and the modes to choose from, versions, documentation files, open tasks with version/column/priority/acceptance.',
            'inputSchema' => ['type' => 'object', 'properties' => ['project' => $projectArg], 'required' => ['project']],
        ],
        [
            'name' => 'set_project_mode',
            'description' => 'Set the work mode of a project (mode_id from project_panel, empty = none). Returns the mode, the pinned plugins/skills and the generated context, which the Bridge applies to the project folder.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'project' => $projectArg,
                'mode_id' => ['type' => 'string', 'description' => 'Mode id, e.g. "p-feature"; empty to clear.'],
            ], 'required' => ['project', 'mode_id']],
        ],
        [
            'name' => 'list_projects',
            'description' => 'List all projects (swimlanes), whether each is linked to a folder, and its task count.',
            'inputSchema' => ['type' => 'object', 'properties' => (object)[]],
        ],
        [
            'name' => 'board_summary',
            'description' => 'Human-readable summary of the board. Optionally filter to a single project.',
            'inputSchema' => ['type' => 'object', 'properties' => ['project' => $projectArg]],
        ],
        [
            'name' => 'list_tasks',
            'description' => 'List active tasks (each prefixed with its short id, e.g. #25), optionally filtered by project and/or column.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'project' => $projectArg,
                'column'  => ['type' => 'string', 'description' => 'Column name filter (partial match).'],
            ]],
        ],
        [
            'name' => 'get_task',
            'description' => 'Get the full details of one task (title, project, column, priority, files, description) by its short id like "25" (or "#25"), or by title.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'id'      => ['type' => 'string', 'description' => 'Short task id, e.g. "25" or "#25".'],
                'title'   => ['type' => 'string', 'description' => 'Task title (partial match) — use if you do not have the id.'],
                'project' => $projectArg,
            ]],
        ],
        [
            'name' => 'add_task',
            'description' => 'Add a task (card) to a project. Goes to the first column ("To Do") unless a column is given.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'project'     => $projectArg,
                'title'       => ['type' => 'string', 'description' => 'Task title.'],
                'description' => ['type' => 'string', 'description' => 'Task details (optional).'],
                'priority'    => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                'column'      => ['type' => 'string', 'description' => 'Target column name (optional, partial match).'],
                'label'       => ['type' => 'string', 'description' => 'Label name (optional, partial match, e.g. "Claude", "Bug").'],
            ], 'required' => ['project', 'title']],
        ],
        [
            'name' => 'move_task',
            'description' => 'Move a task to another column. Match it by short id (e.g. "25") or by title.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'id'      => ['type' => 'string', 'description' => 'Short task id, e.g. "25" or "#25".'],
                'title'   => ['type' => 'string', 'description' => 'Task title (partial match) — use if you do not have the id.'],
                'column'  => ['type' => 'string', 'description' => 'Destination column name (partial match).'],
                'project' => $projectArg,
            ], 'required' => ['column']],
        ],
        [
            'name' => 'complete_task',
            'description' => 'Complete (archive) a task, matched by short id (e.g. "25") or by title. Honors auto-regenerate tasks.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'id'      => ['type' => 'string', 'description' => 'Short task id, e.g. "25" or "#25".'],
                'title'   => ['type' => 'string', 'description' => 'Task title (partial match) — use if you do not have the id.'],
                'project' => $projectArg,
            ]],
        ],
        [
            'name' => 'add_label',
            'description' => 'Create a new label for the board (used to tag tasks). No-op if a label with this exact name already exists.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'name'  => ['type' => 'string', 'description' => 'Label name, e.g. "🎯 Stable".'],
                'color' => ['type' => 'string', 'description' => 'Hex color, e.g. "#8b5cf6" (optional, defaults to purple).'],
            ], 'required' => ['name']],
        ],
        [
            'name' => 'set_task_label',
            'description' => 'Set (or clear) the label on an existing task, matched by short id (e.g. "25") or by title.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'id'      => ['type' => 'string', 'description' => 'Short task id, e.g. "25" or "#25".'],
                'title'   => ['type' => 'string', 'description' => 'Task title (partial match) — use if you do not have the id.'],
                'project' => $projectArg,
                'label'   => ['type' => 'string', 'description' => 'Label name (partial match, e.g. "Stable"). Empty string clears the label.'],
            ], 'required' => ['label']],
        ],
        [
            'name' => 'thread_report',
            'description' => 'Link a Claude Code Project thread (or any cloud session) to a task and report its state. '
                . 'Call it when the thread starts working on the task and again whenever its state changes '
                . '(waiting on the user, pull request ready for review, merged, failed). Repeated calls with the same thread_url update the same entry. '
                . 'Works on archived tasks too, so a thread can report after complete_task.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'id'         => ['type' => 'string', 'description' => 'Short task id, e.g. "25" or "#25".'],
                'title'      => ['type' => 'string', 'description' => 'Task title (partial match) — use if you do not have the id.'],
                'project'    => $projectArg,
                'thread_url' => ['type' => 'string', 'description' => 'URL of this thread/session on claude.ai (https://claude.ai/code/...).'],
                'state'      => ['type' => 'string', 'enum' => MCP_THREAD_STATES,
                    'description' => 'working = running; waiting = needs the user; review = PR open, awaiting review; landing = PR approved/queued; idle = finished, nothing pending; resolved = done (e.g. PR merged); failed = stopped on an error.'],
                'name'       => ['type' => 'string', 'description' => 'Short thread title (optional).'],
                'branch'     => ['type' => 'string', 'description' => 'Git branch the thread works on (optional).'],
                'pr_url'     => ['type' => 'string', 'description' => 'Pull request URL on github.com (optional).'],
                'summary'    => ['type' => 'string', 'description' => 'One or two lines: what was done, or what the thread needs from the user (optional).'],
            ], 'required' => ['thread_url', 'state']],
        ],
        [
            'name' => 'memory_snapshot',
            'description' => 'Read the Claude Code memory of a project, as last collected by the _Ykan board from the user\'s PC: '
                . 'the project CLAUDE.md files, the user ~/.claude/CLAUDE.md, the auto-memory index MEMORY.md and its topic files, '
                . 'plus the open tasks and the tasks completed in the last 90 days. Use it to find duplicated, outdated or contradictory memory, '
                . 'then send your suggestions with memory_propose. It never changes anything.',
            'inputSchema' => ['type' => 'object', 'properties' => ['project' => $projectArg], 'required' => ['project']],
        ],
        [
            'name' => 'memory_propose',
            'description' => 'Send proposed changes to the memory files read with memory_snapshot. Nothing is applied: the user reviews '
                . 'each proposal on the board and applies it. Replaces the previous pending proposals of that project. '
                . 'One proposal per file: action "edit" (new_content = the COMPLETE new file content, keep the YAML frontmatter of memory files), '
                . '"delete" (only topic files of source "memory", never MEMORY.md) or "create" (new topic file of source "memory").',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'project'   => $projectArg,
                'summary'   => ['type' => 'string', 'description' => 'Two or three lines on what you found, in Italian.'],
                'proposals' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'source'      => ['type' => 'string', 'enum' => YKAN_MEMORY_SOURCES, 'description' => 'As listed by memory_snapshot.'],
                    'file'        => ['type' => 'string', 'description' => 'File name as listed by memory_snapshot, e.g. "MEMORY.md", "deploy.md", "CLAUDE.md".'],
                    'action'      => ['type' => 'string', 'enum' => ['edit', 'delete', 'create']],
                    'kind'        => ['type' => 'string', 'enum' => YKAN_MEMORY_KINDS,
                        'description' => 'duplicate = same information in several files; stale = no longer true (e.g. task already done); contradiction; broken_link = MEMORY.md entry without file or file without entry; cleanup = shorter/clearer wording.'],
                    'reason'      => ['type' => 'string', 'description' => 'One line, in Italian: why this change.'],
                    'new_content' => ['type' => 'string', 'description' => 'Complete new content of the file (edit/create).'],
                ], 'required' => ['source', 'file', 'action', 'kind', 'reason']]],
            ], 'required' => ['project', 'proposals']],
        ],
        // -------- Phase 2: Files (scoped to a linked project folder) --------
        [
            'name' => 'list_files',
            'description' => 'List files/folders inside a linked project folder.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'project' => $projectArg,
                'subpath' => ['type' => 'string', 'description' => 'Subfolder relative to the project root (optional).'],
            ], 'required' => ['project']],
        ],
        [
            'name' => 'read_file',
            'description' => 'Read a text file from a linked project folder.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'project' => $projectArg,
                'path'    => ['type' => 'string', 'description' => 'File path relative to the project root.'],
            ], 'required' => ['project', 'path']],
        ],
        [
            'name' => 'edit_file',
            'description' => 'Find-and-replace edit inside a file. Backs up the file first. Fails if the search text is not found.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'project'     => $projectArg,
                'path'        => ['type' => 'string', 'description' => 'File path relative to the project root.'],
                'search'      => ['type' => 'string', 'description' => 'Exact text to find.'],
                'replace'     => ['type' => 'string', 'description' => 'Replacement text.'],
                'replace_all' => ['type' => 'boolean', 'description' => 'Replace every occurrence (default false = must be unique).'],
            ], 'required' => ['project', 'path', 'search', 'replace']],
        ],
        [
            'name' => 'write_file',
            'description' => 'Create or overwrite a file with new content. Backs up any existing file first.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'project' => $projectArg,
                'path'    => ['type' => 'string', 'description' => 'File path relative to the project root.'],
                'content' => ['type' => 'string', 'description' => 'Full new file content.'],
            ], 'required' => ['project', 'path', 'content']],
        ],
        [
            'name' => 'search_files',
            'description' => 'Search for text across a linked project folder. Returns file:line matches.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'project'     => $projectArg,
                'query'       => ['type' => 'string', 'description' => 'Text to search for (case-insensitive).'],
                'subpath'     => ['type' => 'string', 'description' => 'Limit to a subfolder (optional).'],
                'max_results' => ['type' => 'integer', 'description' => 'Max matches to return (default 50).'],
            ], 'required' => ['project', 'query']],
        ],
        // -------- Phase 0: Database --------
        [
            'name' => 'db_list_tables',
            'description' => 'List all tables in the MySQL database, with row counts.',
            'inputSchema' => ['type' => 'object', 'properties' => (object)[]],
        ],
        [
            'name' => 'db_schema',
            'description' => 'Show the CREATE TABLE statement (schema) for a table.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'table' => ['type' => 'string', 'description' => 'Table name.'],
            ], 'required' => ['table']],
        ],
        [
            'name' => 'db_query',
            'description' => 'Run a read-only SELECT query. Returns up to 200 rows as formatted text.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'sql'   => ['type' => 'string', 'description' => 'SELECT query to execute.'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows (default 200, max 1000).'],
            ], 'required' => ['sql']],
        ],
        [
            'name' => 'db_exec',
            'description' => 'Execute a write query (INSERT, UPDATE, DELETE, ALTER, etc.). ALWAYS call db_dump_table on affected tables before a batch of writes.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'sql' => ['type' => 'string', 'description' => 'SQL statement to execute.'],
            ], 'required' => ['sql']],
        ],
        [
            'name' => 'db_dump_table',
            'description' => 'Backup a single table to a SQL dump file in ~/.ykan_backups/_db/ (outside every site). Call this BEFORE any batch of write operations on that table.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'table' => ['type' => 'string', 'description' => 'Table name to backup.'],
            ], 'required' => ['table']],
        ],
        // -------- Phase 0: Mail --------
        [
            'name' => 'send_digest_mail',
            'description' => 'Send an HTML email digest/report to the admin (yurrena@gmail.com). Used by the nightly routine to send the task summary.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'subject' => ['type' => 'string', 'description' => 'Email subject line.'],
                'html'    => ['type' => 'string', 'description' => 'HTML body content.'],
            ], 'required' => ['subject', 'html']],
        ],
        [
            'name' => 'send_gmail',
            'description' => 'Send an email via Gmail (ai.portale3d@gmail.com) instead of PHP mail(). Much better inbox deliverability — use this instead of send_digest_mail when the recipient risks landing in spam.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'to'      => ['type' => 'string', 'description' => 'Recipient email address.'],
                'subject' => ['type' => 'string', 'description' => 'Email subject line.'],
                'html'    => ['type' => 'string', 'description' => 'HTML body content.'],
            ], 'required' => ['to', 'subject', 'html']],
        ],
        [
            'name' => 'read_gmail',
            'description' => 'List recent emails from the ai.portale3d@gmail.com inbox (sender, subject, date, snippet). Optional Gmail search query, e.g. "is:unread" or "from:someone@example.com".',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'query' => ['type' => 'string', 'description' => 'Gmail search query (optional).'],
                'max'   => ['type' => 'integer', 'description' => 'Max messages to return (default 10, max 25).'],
            ]],
        ],
        // -------- Phase 0: Google Tasks sync --------
        [
            'name' => 'sync_google_tasks',
            'description' => 'Sync Ykan tasks with Google Tasks (one Google Tasklist per project). Completion status is bidirectional; title/description/priority/due date only flow Ykan -> Google. Also runs automatically every cron tick.',
            'inputSchema' => ['type' => 'object', 'properties' => (object)[]],
        ],
    ];
}

/** Execute a tool. Returns a plain-text result string. Throws McpError on failure. */
// Registro per la console della board: chi (dal User-Agent) ha chiesto cosa, e com'è andata.
const MCP_ACTIVITY_TXT = [
    'list_projects' => 'elenca i progetti', 'board_summary' => 'riepilogo della board', 'list_tasks' => 'elenca i task',
    'get_task' => 'legge un task', 'add_task' => 'crea un task', 'move_task' => 'sposta un task', 'complete_task' => 'completa un task',
    'add_label' => 'crea una label', 'set_task_label' => 'mette una label a un task', 'thread_report' => 'aggiorna lo stato di un thread',
    'memory_snapshot' => 'legge la memoria salvata', 'memory_propose' => 'propone modifiche alla memoria',
    'list_files' => 'elenca i file sul server', 'read_file' => 'legge un file sul server', 'edit_file' => 'modifica un file sul server',
    'write_file' => 'scrive un file sul server', 'search_files' => 'cerca nei file del server', 'db_list_tables' => 'elenca le tabelle',
    'db_schema' => 'legge lo schema di una tabella', 'db_query' => 'interroga il database', 'db_exec' => 'modifica il database',
    'db_dump_table' => 'esporta una tabella', 'send_digest_mail' => 'manda la mail di riepilogo', 'send_gmail' => 'manda una mail',
    'read_gmail' => 'legge la posta', 'sync_google_tasks' => 'sincronizza Google Tasks',
];
function mcp_activity_text(string $name, array $a): string {
    $bits = [];
    foreach (['project', 'title', 'task', 'task_id', 'id', 'column', 'label', 'state', 'path', 'file', 'table', 'query', 'to', 'subject'] as $k) {
        if (isset($a[$k]) && is_scalar($a[$k]) && $a[$k] !== '') $bits[] = mb_strimwidth((string)$a[$k], 0, 80, '…');
    }
    return (MCP_ACTIVITY_TXT[$name] ?? $name) . ($bits ? ' · ' . implode(' · ', $bits) : '');
}
function mcp_activity(string $text, bool $ok = true): void {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $actor = preg_match('/claude-code/i', $ua) ? 'claude-code' : (preg_match('/claude|anthropic/i', $ua) ? 'claude-app' : 'claude-mcp');
    ykanActivity($actor, $text, $ok, null, $ua);
}

function mcp_run_tool(string $name, array $a): string {
    if ((!ykanIsOwner() || !empty($GLOBALS['mcpBoardOnly'])) && !in_array($name, MCP_USER_TOOLS, true)) {
        throw new McpError("Tool '{$name}' disponibile solo al proprietario di questo Ykan.");
    }
    $data = mcp_load();
    // One-off backfill of short ids for boards created before them.
    if ($data && mcp_ensure_seq($data)) mcp_save($data);

    switch ($name) {

        // ---------------- Phase 1 ----------------
        case 'list_projects': {
            $cards = $data['cards'] ?? [];
            $out = [];
            foreach (($data['swimlanes'] ?? []) as $l) {
                $n = count(array_filter($cards, fn($c) => ($c['swimlane_id'] ?? '') === $l['id'] && empty($c['archived'])));
                $linked = trim((string)($l['path'] ?? '')) !== '';
                $out[] = sprintf('- %s%s — %d active task(s)%s',
                    $l['name'],
                    $linked ? " [folder: {$l['path']}]" : ' [no folder linked]',
                    $n,
                    (!empty($l['url']) ? " ({$l['url']})" : '') . (!empty($l['claude_project_url']) ? " [Claude Project: {$l['claude_project_url']}]" : '')
                );
            }
            return $out ? "Projects:\n" . implode("\n", $out) : 'No projects yet.';
        }

        case 'board_summary': {
            $cols   = array_column($data['columns'] ?? [], 'name', 'id');
            $lanes  = array_column($data['swimlanes'] ?? [], 'name', 'id');
            $labels = array_column($data['labels'] ?? [], 'name', 'id');
            $filter = isset($a['project']) ? mcp_find_lane($data, $a['project']) : null;
            $active = array_filter($data['cards'] ?? [], fn($c) => empty($c['archived'])
                && (!$filter || ($c['swimlane_id'] ?? '') === $filter['id']));

            $title = $filter ? "Project: {$filter['name']}" : ($data['config']['project_name'] ?? 'Board');
            $s = "# $title\n\n";
            foreach (($data['columns'] ?? []) as $col) {
                $cc = array_filter($active, fn($c) => ($c['column_id'] ?? '') === $col['id']);
                $s .= "## {$col['name']} (" . count($cc) . ")\n";
                if (!$cc) { $s .= "  (empty)\n"; }
                foreach ($cc as $c) {
                    $pri = strtoupper($c['priority'] ?? 'medium');
                    $lane = $lanes[$c['swimlane_id'] ?? ''] ?? '';
                    $laneStr = (!$filter && $lane && $lane !== 'Default') ? " @$lane" : '';
                    $lbl = isset($c['label_id']) ? ($labels[$c['label_id']] ?? '') : '';
                    $lblStr = $lbl ? " [$lbl]" : '';
                    $s .= "  - [$pri]$lblStr {$c['title']}$laneStr\n";
                }
                $s .= "\n";
            }
            return $s;
        }

        case 'list_tasks': {
            $cols   = array_column($data['columns'] ?? [], 'name', 'id');
            $lanes  = array_column($data['swimlanes'] ?? [], 'name', 'id');
            $filter = isset($a['project']) ? mcp_find_lane($data, $a['project']) : null;
            $colName = isset($a['column']) ? trim($a['column']) : '';
            $rows = [];
            foreach (($data['cards'] ?? []) as $c) {
                if (!empty($c['archived'])) continue;
                if ($filter && ($c['swimlane_id'] ?? '') !== $filter['id']) continue;
                $col = $cols[$c['column_id'] ?? ''] ?? '?';
                if ($colName !== '' && stripos($col, $colName) === false) continue;
                $lane = $lanes[$c['swimlane_id'] ?? ''] ?? '';
                $sid = isset($c['seq']) ? '#' . $c['seq'] . ' ' : '';
                $rows[] = "- {$sid}[$col] {$c['title']} (" . ($c['priority'] ?? 'medium') . ($filter ? '' : ", @$lane") . ')';
            }
            return $rows ? implode("\n", $rows) : 'No matching tasks.';
        }

        case 'add_task': {
            $lane = mcp_find_lane($data, (string)($a['project'] ?? ''));
            if (!$lane) throw new McpError("Project '" . ($a['project'] ?? '') . "' not found. Available: " . mcp_project_names($data));
            $title = trim((string)($a['title'] ?? ''));
            if ($title === '') throw new McpError('Title is required.');

            $colId = $data['columns'][0]['id'] ?? 'col_1';
            if (!empty($a['column'])) {
                foreach (($data['columns'] ?? []) as $col) {
                    if (stripos($col['name'], (string)$a['column']) !== false) { $colId = $col['id']; break; }
                }
            }
            $priority = $a['priority'] ?? 'medium';
            if (!in_array($priority, ['high', 'medium', 'low'], true)) $priority = 'medium';

            $labelId = null;
            if (!empty($a['label'])) {
                foreach (($data['labels'] ?? []) as $lbl) {
                    if (stripos($lbl['name'], (string)$a['label']) !== false) { $labelId = $lbl['id']; break; }
                }
            }

            $seq = mcp_alloc_seq($data);
            $card = [
                'id' => mcp_id('card'), 'seq' => $seq, 'title' => $title,
                'description' => (string)($a['description'] ?? ''),
                'priority' => $priority, 'due_date' => null, 'next_check' => null,
                'label_id' => $labelId, 'column_id' => $colId, 'swimlane_id' => $lane['id'],
                'archived' => false, 'auto_regenerate' => false, 'regenerate_delay_days' => 0,
                'files' => [], 'position' => 0,
                'created_at' => date('Y-m-d H:i:s'), 'regenerated_count' => 0,
            ];
            $data['cards'][] = $card;
            mcp_save($data);
            mcp_audit('add_task', ['project' => $lane['name'], 'title' => $title, 'seq' => $seq]);
            return "Added task #$seq '$title' to project '{$lane['name']}'.";
        }

        case 'move_task': {
            $needle = trim((string)($a['id'] ?? $a['title'] ?? ''));
            $colName = trim((string)($a['column'] ?? ''));
            $filter = isset($a['project']) ? mcp_find_lane($data, $a['project']) : null;
            $target = null;
            foreach (($data['columns'] ?? []) as $col) {
                if (stripos($col['name'], $colName) !== false) { $target = $col; break; }
            }
            if (!$target) throw new McpError("Column '$colName' not found. Available: " . implode(', ', array_column($data['columns'] ?? [], 'name')));
            $i = mcp_find_card_index($data, $needle, $filter);
            if ($i === null) throw new McpError("Task '$needle' not found.");
            if (($data['cards'][$i]['column_id'] ?? '') !== $target['id']) $data['cards'][$i]['moved_at'] = date('Y-m-d H:i:s');
            $data['cards'][$i]['column_id'] = $target['id'];
            $data['cards'][$i]['updated_at'] = date('Y-m-d H:i:s');
            mcp_save($data);
            $c = $data['cards'][$i];
            mcp_audit('move_task', ['seq' => $c['seq'] ?? null, 'title' => $c['title'], 'column' => $target['name']]);
            return 'Moved #' . ($c['seq'] ?? '?') . " '{$c['title']}' to '{$target['name']}'.";
        }

        case 'complete_task': {
            $needle = trim((string)($a['id'] ?? $a['title'] ?? ''));
            $filter = isset($a['project']) ? mcp_find_lane($data, $a['project']) : null;
            $i = mcp_find_card_index($data, $needle, $filter);
            if ($i === null) throw new McpError("Task '$needle' not found.");
            $c = &$data['cards'][$i];
            $c['archived'] = true;
            $c['archived_at'] = date('Y-m-d H:i:s');
            $msg = 'Completed and archived #' . ($c['seq'] ?? '?') . " '{$c['title']}'.";
            if (!empty($c['auto_regenerate'])) {
                $delay = (int)($c['regenerate_delay_days'] ?? 0);
                $due = $delay > 0 ? date('Y-m-d', strtotime("+$delay days")) : null;
                $data['cards'][] = [
                    'id' => mcp_id('card'), 'seq' => mcp_alloc_seq($data), 'title' => $c['title'],
                    'description' => $c['description'] ?? '', 'priority' => $c['priority'] ?? 'medium',
                    'due_date' => $due, 'next_check' => $due, 'label_id' => $c['label_id'] ?? null,
                    'column_id' => $data['columns'][0]['id'], 'swimlane_id' => $c['swimlane_id'],
                    'archived' => false, 'auto_regenerate' => true, 'regenerate_delay_days' => $delay,
                    'position' => 0, 'created_at' => date('Y-m-d H:i:s'),
                    'regenerated_count' => ($c['regenerated_count'] ?? 0) + 1, 'regenerated_from' => $c['id'],
                ];
                $msg .= ' Task auto-regenerated' . ($due ? " (due $due)" : '') . '.';
            }
            unset($c);
            mcp_save($data);
            mcp_audit('complete_task', ['seq' => $data['cards'][$i]['seq'] ?? null, 'title' => $data['cards'][$i]['title']]);
            return $msg;
        }

        case 'add_label': {
            $name = trim((string)($a['name'] ?? ''));
            if ($name === '') throw new McpError('Label name is required.');
            foreach (($data['labels'] ?? []) as $lbl) {
                if (mb_strtolower($lbl['name']) === mb_strtolower($name)) {
                    return "Label '{$lbl['name']}' already exists (id {$lbl['id']}).";
                }
            }
            $color = trim((string)($a['color'] ?? '')) ?: '#8b5cf6';
            $label = ['id' => mcp_id('lbl'), 'name' => $name, 'color' => $color];
            $data['labels'][] = $label;
            mcp_save($data);
            mcp_audit('add_label', ['name' => $name, 'color' => $color]);
            return "Added label '$name' (id {$label['id']}).";
        }

        case 'set_task_label': {
            $needle = trim((string)($a['id'] ?? $a['title'] ?? ''));
            $filter = isset($a['project']) ? mcp_find_lane($data, $a['project']) : null;
            $i = mcp_find_card_index($data, $needle, $filter);
            if ($i === null) throw new McpError("Task '$needle' not found.");
            $labelArg = trim((string)($a['label'] ?? ''));
            $labelId = null; $labelName = '(nessuna)';
            if ($labelArg !== '') {
                foreach (($data['labels'] ?? []) as $lbl) {
                    if (stripos($lbl['name'], $labelArg) !== false) { $labelId = $lbl['id']; $labelName = $lbl['name']; break; }
                }
                if ($labelId === null) throw new McpError("Label '$labelArg' not found. Available: " . implode(', ', array_column($data['labels'] ?? [], 'name')));
            }
            $data['cards'][$i]['label_id'] = $labelId;
            $data['cards'][$i]['updated_at'] = date('Y-m-d H:i:s');
            mcp_save($data);
            $c = $data['cards'][$i];
            mcp_audit('set_task_label', ['seq' => $c['seq'] ?? null, 'title' => $c['title'], 'label' => $labelName]);
            return 'Set label on #' . ($c['seq'] ?? '?') . " '{$c['title']}' to $labelName.";
        }

        // Pannello della mod ykan-board (Claude Code): tutto il progetto in un colpo, in JSON.
        case 'project_panel': {
            $lane = mcp_find_lane($data, (string)($a['project'] ?? ''));
            if (!$lane) throw new McpError("Project '" . ($a['project'] ?? '') . "' not found. Available: " . mcp_project_names($data));
            $cols = array_column($data['columns'] ?? [], 'name', 'id');
            $versions = ykanActiveVersions($lane);
            $cards = [];
            foreach (($data['cards'] ?? []) as $c) {
                if (!empty($c['archived']) || ($c['swimlane_id'] ?? '') !== $lane['id']) continue;
                $cards[] = [
                    'id' => (string)($c['seq'] ?? ''), 'title' => (string)$c['title'],
                    'column' => $cols[$c['column_id'] ?? ''] ?? '?', 'priority' => (string)($c['priority'] ?? 'medium'),
                    'version_id' => ykanCardVersion($c, $lane),
                    'description' => mb_substr((string)($c['description'] ?? ''), 0, 600),
                    'acceptance' => array_values((array)($c['acceptance'] ?? [])),
                    'depends_on' => array_values((array)($c['depends_on'] ?? [])),
                    'epic' => $c['epic'] ?? null,
                ];
            }
            $modes = array_map(fn($m) => ['id' => (string)$m['id'], 'name' => (string)($m['name'] ?? ''), 'icon' => (string)($m['icon'] ?? ''),
                'description' => (string)($m['description'] ?? '')], (array)($data['config']['work_modes'] ?? []));
            return json_encode([
                'project' => $lane['name'], 'mode_id' => (string)($lane['mode_id'] ?? ''), 'modes' => $modes,
                'versions' => array_map(fn($v) => ['id' => $v['id'], 'name' => $v['name']], $versions),
                'doc_files' => array_values(array_map(fn($d) => (string)($d['path'] ?? ''), array_filter((array)($lane['doc_files'] ?? []), fn($d) => ($d['type'] ?? 'file') === 'file'))),
                'columns' => array_values($cols), 'cards' => $cards,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        case 'set_project_mode': {
            $lane = mcp_find_lane($data, (string)($a['project'] ?? ''));
            if (!$lane) throw new McpError("Project '" . ($a['project'] ?? '') . "' not found.");
            $modeId = trim((string)($a['mode_id'] ?? ''));
            if (!preg_match('/^[\w-]{0,40}$/', $modeId)) throw new McpError('mode_id non valido.');
            $mode = null;
            foreach ((array)($data['config']['work_modes'] ?? []) as $m) if (($m['id'] ?? '') === $modeId) $mode = $m;
            if ($modeId !== '' && !$mode) throw new McpError("Modalità '$modeId' non trovata.");
            foreach ($data['swimlanes'] as &$l) {
                if ($l['id'] === $lane['id']) { $l['mode_id'] = $modeId; $lane = $l; }
            }
            unset($l);
            mcp_save($data);
            return json_encode([
                'mode' => $mode,
                'pinned' => ['global' => $data['config']['mode_pinned'] ?? null, 'project' => $lane['mode_pinned'] ?? null],
                'context' => $modeId !== '' ? (string)(($lane['mode_contexts'] ?? [])[$modeId] ?? '') : '',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        case 'get_task': {
            $needle = trim((string)($a['id'] ?? $a['title'] ?? ''));
            $filter = isset($a['project']) ? mcp_find_lane($data, $a['project']) : null;
            $i = mcp_find_card_index($data, $needle, $filter);
            if ($i === null) throw new McpError("Task '$needle' not found.");
            $c = $data['cards'][$i];
            $cols  = array_column($data['columns'] ?? [], 'name', 'id');
            $lanes = array_column($data['swimlanes'] ?? [], 'name', 'id');
            $labels = array_column($data['labels'] ?? [], 'name', 'id');
            $out = [];
            $out[] = 'Task #' . ($c['seq'] ?? '?') . ': ' . $c['title'];
            $out[] = 'Project: ' . ($lanes[$c['swimlane_id'] ?? ''] ?? '?');
            $out[] = 'Column: ' . ($cols[$c['column_id'] ?? ''] ?? '?') . '   Priority: ' . ($c['priority'] ?? 'medium');
            if (!empty($c['label_id'])) $out[] = 'Label: ' . ($labels[$c['label_id']] ?? '?');
            if (!empty($c['due_date'])) $out[] = 'Due: ' . $c['due_date'];
            if (!empty($c['files'])) $out[] = 'Files: ' . implode(', ', array_map(fn($f) => is_array($f) ? ($f['path'] ?? '') : $f, $c['files']));
            foreach (($c['threads'] ?? []) as $t) {
                $out[] = 'Thread [' . ($t['state'] ?? '?') . ']: ' . ($t['name'] ?? $t['url'])
                    . (!empty($t['pr_url']) ? ' — PR ' . $t['pr_url'] : '') . (!empty($t['summary']) ? ' — ' . $t['summary'] : '');
            }
            $out[] = '';
            $out[] = trim((string)($c['description'] ?? '')) !== '' ? $c['description'] : '(no description)';
            return implode("\n", $out);
        }

        case 'thread_report': {
            $needle = trim((string)($a['id'] ?? $a['title'] ?? ''));
            $filter = isset($a['project']) ? mcp_find_lane($data, $a['project']) : null;
            $i = mcp_find_card_index($data, $needle, $filter);
            if ($i === null && preg_match('/^#?(\d+)$/', $needle, $m)) {
                // Anche le card già archiviate: il thread può riferire dopo complete_task.
                foreach (($data['cards'] ?? []) as $k => $c) if ((int)($c['seq'] ?? 0) === (int)$m[1]) { $i = $k; break; }
            }
            if ($i === null) throw new McpError("Task '$needle' not found.");
            $url = trim((string)($a['thread_url'] ?? ''));
            if (!preg_match('~^https://claude\.ai/[\w\-./?=&%#]+$~', $url)) throw new McpError('thread_url must be a https://claude.ai/... link.');
            $state = (string)($a['state'] ?? '');
            if (!in_array($state, MCP_THREAD_STATES, true)) throw new McpError('state must be one of: ' . implode(', ', MCP_THREAD_STATES));
            $pr = trim((string)($a['pr_url'] ?? ''));
            if ($pr !== '' && !preg_match('~^https://github\.com/[\w.-]+/[\w.-]+/pull/\d+$~', $pr)) throw new McpError('pr_url must be a https://github.com/<owner>/<repo>/pull/<n> link.');
            $clip = fn($k, $n) => mb_substr(trim((string)($a[$k] ?? '')), 0, $n);

            $threads = $data['cards'][$i]['threads'] ?? [];
            $now = date('Y-m-d H:i:s');
            $entry = null;
            foreach ($threads as $k => $t) if (($t['url'] ?? '') === $url) { $entry = $k; break; }
            if ($entry === null) { $threads[] = ['url' => $url, 'created_at' => $now]; $entry = count($threads) - 1; }
            $t = &$threads[$entry];
            $t['state'] = $state;
            $t['updated_at'] = $now;
            foreach (['name' => 120, 'branch' => 120, 'summary' => 500] as $k => $n) if ($clip($k, $n) !== '') $t[$k] = $clip($k, $n);
            if ($pr !== '') $t['pr_url'] = $pr;
            unset($t);
            $data['cards'][$i]['threads'] = $threads;
            $data['cards'][$i]['updated_at'] = $now;
            mcp_save($data);
            $c = $data['cards'][$i];
            mcp_audit('thread_report', ['seq' => $c['seq'] ?? null, 'state' => $state, 'url' => $url]);
            return 'Thread linked to #' . ($c['seq'] ?? '?') . " '{$c['title']}' (state: $state).";
        }

        case 'memory_snapshot': {
            $lane = mcp_find_lane($data, (string)($a['project'] ?? ''));
            if (!$lane) throw new McpError("Project '" . ($a['project'] ?? '') . "' not found. Available: " . mcp_project_names($data));
            $r = $data['memory_reviews'][$lane['id']] ?? null;
            if (!$r || empty($r['files'])) {
                throw new McpError("No memory snapshot for '{$lane['name']}'. Ask the user to press \"Ottimizza con Claude\" in _Ykan (Claude → Memoria) first.");
            }
            $out = ["# Memoria di Claude Code — progetto {$lane['name']}",
                "Snapshot del {$r['snapshot_at']}" . (!empty($r['pc']) ? " dal PC {$r['pc']}" : '') . '.',
                'Fonti: memory = auto memory del progetto (MEMORY.md è l\'indice), project = CLAUDE.md nella cartella del progetto, user = ~/.claude/CLAUDE.md (vale per TUTTI i progetti).', ''];
            foreach ($r['files'] as $f) {
                $out[] = "===== [{$f['source']}] {$f['file']}" . (!empty($f['modified']) ? " (modificato {$f['modified']})" : '') . ' =====';
                $out[] = rtrim($f['content']);
                $out[] = '';
            }
            $cols = array_column($data['columns'] ?? [], 'name', 'id');
            $open = []; $done = [];
            $cut = strtotime('-90 days');
            foreach (($data['cards'] ?? []) as $c) {
                if (($c['swimlane_id'] ?? '') !== $lane['id']) continue;
                $line = '#' . ($c['seq'] ?? '?') . ' ' . $c['title'];
                if (empty($c['archived'])) $open[] = '- ' . $line . ' [' . ($cols[$c['column_id'] ?? ''] ?? '?') . ']';
                elseif (strtotime($c['archived_at'] ?? '') >= $cut) $done[] = '- ' . $line . ' (chiuso il ' . substr((string)$c['archived_at'], 0, 10) . ')';
            }
            $out[] = '===== Task aperti (' . count($open) . ') =====';
            $out[] = $open ? implode("\n", $open) : '(nessuno)';
            $out[] = '';
            $out[] = '===== Task chiusi negli ultimi 90 giorni (' . count($done) . ') =====';
            $out[] = $done ? implode("\n", $done) : '(nessuno)';
            if (!empty($lane['github_repo'])) $out[] = "\nRepository GitHub del progetto: {$lane['github_repo']}";
            return implode("\n", $out);
        }

        case 'memory_propose': {
            $lane = mcp_find_lane($data, (string)($a['project'] ?? ''));
            if (!$lane) throw new McpError("Project '" . ($a['project'] ?? '') . "' not found. Available: " . mcp_project_names($data));
            $r = $data['memory_reviews'][$lane['id']] ?? null;
            if (!$r || empty($r['files'])) throw new McpError('No memory snapshot for this project: call memory_snapshot first.');
            $known = [];
            foreach ($r['files'] as $f) $known[ykanMemoryFileKey($f['source'], $f['file'])] = $f;
            $list = is_array($a['proposals'] ?? null) ? $a['proposals'] : [];
            if (!$list) throw new McpError('proposals is empty.');
            if (count($list) > 40) throw new McpError('Too many proposals (max 40).');
            $props = []; $seen = [];
            foreach ($list as $n => $pr) {
                $source = (string)($pr['source'] ?? ''); $file = (string)($pr['file'] ?? '');
                $action = (string)($pr['action'] ?? ''); $kind = (string)($pr['kind'] ?? 'other');
                $key = ykanMemoryFileKey($source, $file);
                $where = 'Proposal ' . ($n + 1) . " ($source/$file)";
                if (!ykanMemoryValidFile($source, $file)) throw new McpError("$where: unknown source/file.");
                if (isset($seen[$key])) throw new McpError("$where: only one proposal per file.");
                $seen[$key] = true;
                if (!in_array($action, ['edit', 'delete', 'create'], true)) throw new McpError("$where: action must be edit, delete or create.");
                if (!in_array($kind, YKAN_MEMORY_KINDS, true)) $kind = 'other';
                $exists = isset($known[$key]);
                if ($action === 'create' && ($exists || $source !== 'memory')) throw new McpError("$where: create is only for new files of source memory.");
                if ($action !== 'create' && !$exists) throw new McpError("$where: file not in the snapshot.");
                if ($action === 'delete' && ($source !== 'memory' || $file === 'MEMORY.md')) throw new McpError("$where: only memory topic files can be deleted.");
                $new = (string)($pr['new_content'] ?? '');
                if ($action !== 'delete' && trim($new) === '') throw new McpError("$where: new_content is required.");
                if (strlen($new) > YKAN_MEMORY_MAX_FILE) throw new McpError("$where: new_content too large.");
                if ($action === 'edit' && $new === $known[$key]['content']) continue; // nessuna modifica reale
                $props[] = ['id' => 'p' . ($n + 1) . '_' . bin2hex(random_bytes(3)), 'source' => $source, 'file' => $file,
                    'action' => $action, 'kind' => $kind, 'reason' => mb_substr(trim((string)($pr['reason'] ?? '')), 0, 400),
                    'old_content' => $exists ? $known[$key]['content'] : '', 'base_sha' => $exists ? $known[$key]['sha'] : null,
                    'new_content' => $action === 'delete' ? '' : $new, 'status' => 'pending'];
            }
            $keep = array_values(array_filter($r['proposals'] ?? [], fn($p) => ($p['status'] ?? '') !== 'pending'));
            $data['memory_reviews'][$lane['id']]['proposals'] = array_merge($keep, $props);
            $data['memory_reviews'][$lane['id']]['summary'] = mb_substr(trim((string)($a['summary'] ?? '')), 0, 1500);
            $data['memory_reviews'][$lane['id']]['proposed_at'] = date('Y-m-d H:i:s');
            mcp_save($data);
            mcp_audit('memory_propose', ['project' => $lane['name'], 'proposals' => count($props)]);
            return count($props) . " proposal(s) saved for '{$lane['name']}'. The user will review and apply them from _Ykan (Claude → Memoria).";
        }

        // ---------------- Phase 2 ----------------
        case 'list_files': {
            [$lane, $base] = mcp_project_dir($data, (string)($a['project'] ?? ''));
            $dir = mcp_safe_path($base, (string)($a['subpath'] ?? ''));
            if (!is_dir($dir)) throw new McpError('Not a folder: ' . ($a['subpath'] ?? '/'));
            $items = @scandir($dir) ?: [];
            $out = [];
            foreach ($items as $it) {
                if ($it === '.' || $it === '..' || $it === '.ykan_backups') continue;
                $full = $dir . '/' . $it;
                $out[] = (is_dir($full) ? '[dir]  ' : '[file] ') . $it . (is_file($full) ? ' (' . filesize($full) . ' B)' : '');
            }
            sort($out);
            return $out ? "Project '{$lane['name']}' — " . ($a['subpath'] ?? '/') . ":\n" . implode("\n", $out) : '(empty folder)';
        }

        case 'read_file': {
            [$lane, $base] = mcp_project_dir($data, (string)($a['project'] ?? ''));
            $file = mcp_safe_path($base, (string)($a['path'] ?? ''));
            if (!is_file($file)) throw new McpError('File not found: ' . ($a['path'] ?? ''));
            if (filesize($file) > MCP_MAX_READ) throw new McpError('File too large to read (> ' . MCP_MAX_READ . ' bytes).');
            return (string)file_get_contents($file);
        }

        case 'edit_file': {
            [$lane, $base] = mcp_project_dir($data, (string)($a['project'] ?? ''));
            $file = mcp_safe_path($base, (string)($a['path'] ?? ''));
            if (!is_file($file)) throw new McpError('File not found: ' . ($a['path'] ?? ''));
            $search  = (string)($a['search'] ?? '');
            $replace = (string)($a['replace'] ?? '');
            if ($search === '') throw new McpError('search must not be empty.');
            $content = (string)file_get_contents($file);
            $count = substr_count($content, $search);
            if ($count === 0) throw new McpError('Search text not found in file.');
            if ($count > 1 && empty($a['replace_all'])) {
                throw new McpError("Search text appears $count times. Set replace_all=true or make it unique.");
            }
            $new = empty($a['replace_all'])
                ? preg_replace('/' . preg_quote($search, '/') . '/', str_replace('$', '\\$', $replace), $content, 1)
                : str_replace($search, $replace, $content);
            mcp_backup($base, $file);
            if (file_put_contents($file, $new) === false) throw new McpError('Write failed (check file permissions).');
            mcp_audit('edit_file', ['project' => $lane['name'], 'path' => $a['path'], 'replacements' => empty($a['replace_all']) ? 1 : $count]);
            return "Edited {$a['path']} in '{$lane['name']}' (" . (empty($a['replace_all']) ? 1 : $count) . ' replacement(s)). Backup saved.';
        }

        case 'write_file': {
            [$lane, $base] = mcp_project_dir($data, (string)($a['project'] ?? ''));
            $file = mcp_safe_path($base, (string)($a['path'] ?? ''));
            $content = (string)($a['content'] ?? '');
            if (strlen($content) > MCP_MAX_WRITE) throw new McpError('Content too large (> ' . MCP_MAX_WRITE . ' bytes).');
            $existed = is_file($file);
            mcp_backup($base, $file);
            @mkdir(dirname($file), 0775, true);
            if (file_put_contents($file, $content) === false) throw new McpError('Write failed (check file permissions).');
            mcp_audit('write_file', ['project' => $lane['name'], 'path' => $a['path'], 'bytes' => strlen($content), 'existed' => $existed]);
            return ($existed ? 'Overwrote ' : 'Created ') . "{$a['path']} in '{$lane['name']}' (" . strlen($content) . ' bytes)' . ($existed ? '. Backup saved.' : '.');
        }

        case 'search_files': {
            [$lane, $base] = mcp_project_dir($data, (string)($a['project'] ?? ''));
            $start = mcp_safe_path($base, (string)($a['subpath'] ?? ''));
            $query = (string)($a['query'] ?? '');
            if ($query === '') throw new McpError('query must not be empty.');
            $max = max(1, (int)($a['max_results'] ?? 50));
            $skipDirs = ['.git', 'node_modules', 'vendor', '.ykan_backups', 'cache', 'tmp'];
            $skipExt  = ['png','jpg','jpeg','gif','webp','ico','pdf','zip','gz','tar','mp4','mp3','woff','woff2','ttf','eot'];
            $hits = [];
            $it = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($start, FilesystemIterator::SKIP_DOTS),
                    function ($cur) use ($skipDirs) {
                        return !($cur->isDir() && in_array($cur->getFilename(), $skipDirs, true));
                    }
                )
            );
            foreach ($it as $f) {
                if (count($hits) >= $max) break;
                if (!$f->isFile() || $f->getSize() > MCP_MAX_READ) continue;
                if (in_array(strtolower($f->getExtension()), $skipExt, true)) continue;
                $rel = ltrim(substr($f->getPathname(), strlen($base)), '/');
                $lines = @file($f->getPathname(), FILE_IGNORE_NEW_LINES);
                if (!$lines) continue;
                foreach ($lines as $i => $line) {
                    if (stripos($line, $query) !== false) {
                        $hits[] = $rel . ':' . ($i + 1) . ': ' . trim(substr($line, 0, 200));
                        if (count($hits) >= $max) break;
                    }
                }
            }
            return $hits ? implode("\n", $hits) : "No matches for '$query'.";
        }
        // ---------------- Phase 0: Database ----------------
        case 'db_list_tables': {
            $pdo = mcp_pdo();
            $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
            if (!$tables) return 'No tables found.';
            $out = [];
            foreach ($tables as $t) {
                $row = $pdo->query("SELECT COUNT(*) AS c FROM `" . str_replace('`', '``', $t) . "`")->fetch();
                $out[] = sprintf('- %s (%s rows)', $t, number_format((int)$row['c']));
            }
            return "Tables in " . MCP_DB_NAME . ":\n" . implode("\n", $out);
        }

        case 'db_schema': {
            $table = trim((string)($a['table'] ?? ''));
            if ($table === '') throw new McpError('table is required.');
            $pdo = mcp_pdo();
            $stmt = $pdo->query("SHOW CREATE TABLE `" . str_replace('`', '``', $table) . "`");
            $row = $stmt->fetch();
            if (!$row) throw new McpError("Table '$table' not found.");
            return $row['Create Table'] ?? $row[array_keys($row)[1]] ?? 'No schema.';
        }

        case 'db_query': {
            $sql = trim((string)($a['sql'] ?? ''));
            if ($sql === '') throw new McpError('sql is required.');
            if (!preg_match('/^\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $sql)) {
                throw new McpError('db_query allows only SELECT / SHOW / DESCRIBE / EXPLAIN. Use db_exec for writes.');
            }
            $limit = max(1, min(1000, (int)($a['limit'] ?? 200)));
            if (!preg_match('/\bLIMIT\s+\d/i', $sql)) {
                $sql = rtrim($sql, "; \t\n\r") . " LIMIT $limit";
            }
            $pdo = mcp_pdo();
            $stmt = $pdo->query($sql);
            $rows = $stmt->fetchAll();
            if (!$rows) return '(no rows)';
            $cols = array_keys($rows[0]);
            $lines = [implode("\t", $cols)];
            foreach ($rows as $r) {
                $vals = [];
                foreach ($cols as $c) $vals[] = $r[$c] === null ? 'NULL' : (string)$r[$c];
                $lines[] = implode("\t", $vals);
            }
            $result = implode("\n", $lines);
            if (strlen($result) > 100_000) $result = substr($result, 0, 100_000) . "\n... (truncated)";
            mcp_audit('db_query', ['sql' => substr($sql, 0, 500), 'rows' => count($rows)]);
            return $result;
        }

        case 'db_exec': {
            $sql = trim((string)($a['sql'] ?? ''));
            if ($sql === '') throw new McpError('sql is required.');
            if (preg_match('/^\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $sql)) {
                throw new McpError('Use db_query for read queries, not db_exec.');
            }
            $pdo = mcp_pdo();
            $affected = $pdo->exec($sql);
            mcp_audit('db_exec', ['sql' => substr($sql, 0, 500), 'affected' => $affected]);
            return "Executed. Rows affected: $affected";
        }

        case 'db_dump_table': {
            $table = trim((string)($a['table'] ?? ''));
            if ($table === '') throw new McpError('table is required.');
            $safeTable = str_replace('`', '``', $table);
            $pdo = mcp_pdo();
            // Verify table exists
            $check = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table))->fetch();
            if (!$check) throw new McpError("Table '$table' not found.");
            // Get CREATE TABLE
            $create = $pdo->query("SHOW CREATE TABLE `$safeTable`")->fetch();
            $createSql = $create['Create Table'] ?? $create[array_keys($create)[1]] ?? '';
            // Dump rows
            $rows = $pdo->query("SELECT * FROM `$safeTable`")->fetchAll();
            $dump = "-- Backup of `$table` — " . date('Y-m-d H:i:s') . "\n";
            $dump .= "-- Rows: " . count($rows) . "\n\n";
            $dump .= "DROP TABLE IF EXISTS `$safeTable`;\n$createSql;\n\n";
            if ($rows) {
                $cols = array_keys($rows[0]);
                $colList = implode(', ', array_map(fn($c) => "`" . str_replace('`', '``', $c) . "`", $cols));
                foreach ($rows as $r) {
                    $vals = [];
                    foreach ($cols as $c) {
                        $vals[] = $r[$c] === null ? 'NULL' : $pdo->quote((string)$r[$c]);
                    }
                    $dump .= "INSERT INTO `$safeTable` ($colList) VALUES (" . implode(', ', $vals) . ");\n";
                }
            }
            @mkdir(MCP_DB_BACKUP_DIR, 0775, true);
            $file = MCP_DB_BACKUP_DIR . '/' . $table . '_' . date('Ymd-His') . '.sql';
            if (file_put_contents($file, $dump) === false) {
                throw new McpError('Failed to write backup file.');
            }
            mcp_audit('db_dump_table', ['table' => $table, 'rows' => count($rows), 'file' => basename($file)]);
            return "Backup saved: " . basename($file) . " (" . count($rows) . " rows, " . strlen($dump) . " bytes)";
        }

        // ---------------- Phase 0: Mail ----------------
        case 'send_digest_mail': {
            $subject = trim((string)($a['subject'] ?? ''));
            $html    = (string)($a['html'] ?? '');
            if ($subject === '') throw new McpError('subject is required.');
            if ($html === '') throw new McpError('html is required.');

            // Prefer Gmail (better deliverability than mail() on OVH shared hosting);
            // fall back to mail() if Gmail isn't configured or the send fails, so the
            // nightly routine never silently loses its digest.
            if (function_exists('gmail_send_mail') && MCP_GMAIL_REFRESH_TOKEN !== '') {
                [$ok, $info] = gmail_send_mail(MCP_MAIL_TO, $subject, $html, 'Ykan AI <' . MCP_GMAIL_FROM . '>',
                    MCP_GMAIL_CLIENT_ID, MCP_GMAIL_CLIENT_SECRET, MCP_GMAIL_REFRESH_TOKEN);
                if ($ok) {
                    mcp_audit('send_digest_mail', ['to' => MCP_MAIL_TO, 'subject' => $subject, 'via' => 'gmail', 'id' => $info]);
                    return "Mail sent to " . MCP_MAIL_TO . " via Gmail — subject: $subject (id: $info)";
                }
                $gmailError = $info;
            } else {
                $gmailError = 'not configured';
            }

            [$ok, $info] = mcp_send_mail(MCP_MAIL_TO, $subject, $html);
            mcp_audit('send_digest_mail', ['to' => MCP_MAIL_TO, 'subject' => $subject, 'via' => 'mail()', 'ok' => $ok, 'gmail_error' => $gmailError]);
            if (!$ok) throw new McpError("Gmail failed ($gmailError) and mail() fallback failed too: $info");
            return "Mail sent to " . MCP_MAIL_TO . " via mail() fallback (Gmail: $gmailError) — subject: $subject";
        }

        case 'send_gmail': {
            $to = trim((string)($a['to'] ?? ''));
            $subject = trim((string)($a['subject'] ?? ''));
            $html = (string)($a['html'] ?? '');
            if ($to === '' || $subject === '' || $html === '') throw new McpError('to, subject and html are required.');
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new McpError("'$to' non è un indirizzo email valido.");
            $id = mcp_gmail_send($to, $subject, $html);
            mcp_audit('send_gmail', ['to' => $to, 'subject' => $subject, 'id' => $id]);
            return "Email inviata a $to via Gmail (id: $id).";
        }

        case 'read_gmail': {
            $query = trim((string)($a['query'] ?? ''));
            $max = (int)($a['max'] ?? 10);
            $msgs = mcp_gmail_list($query, $max);
            mcp_audit('read_gmail', ['query' => $query, 'count' => count($msgs)]);
            if (!$msgs) return 'Nessuna email trovata.';
            $out = [];
            foreach ($msgs as $m) {
                $out[] = "- [{$m['date']}] {$m['from']} — {$m['subject']}\n  {$m['snippet']}";
            }
            return implode("\n", $out);
        }

        case 'sync_google_tasks': {
            $syncFile = __DIR__ . '/tasks_sync.php';
            if (!is_file($syncFile)) throw new McpError('tasks_sync.php mancante sul server.');
            require_once $syncFile;
            if (!function_exists('ykan_tasks_sync')) throw new McpError('ykan_tasks_sync non disponibile.');
            $result = ykan_tasks_sync();
            mcp_audit('sync_google_tasks', ['ok' => $result['ok'] ?? false] + ($result['stats'] ?? []));
            if (empty($result['ok'])) throw new McpError($result['error'] ?? 'Sync fallita.');
            return $result['summary'];
        }
    }
    throw new McpError("Unknown tool: $name");
}

// ============================================================================
// JSON-RPC 2.0 dispatch
// ============================================================================
function mcp_result(mixed $id, array $result): array {
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
}
function mcp_rpc_error(mixed $id, int $code, string $message): array {
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
}

function mcp_handle(array $msg): ?array {
    $id     = $msg['id'] ?? null;
    $method = $msg['method'] ?? '';
    $params = $msg['params'] ?? [];
    $isNotification = !array_key_exists('id', $msg);

    switch ($method) {
        case 'initialize':
            $ci = $params['clientInfo'] ?? [];
            mcp_activity('si collega al server MCP' . (!empty($ci['name']) ? ' (' . $ci['name'] . (!empty($ci['version']) ? ' ' . $ci['version'] : '') . ')' : ''));
            return mcp_result($id, [
                'protocolVersion' => $params['protocolVersion'] ?? '2025-06-18',
                'capabilities'    => ['tools' => (object)[]],
                'serverInfo'      => ['name' => '_Ykan MCP', 'version' => '1.0.0'],
            ]);

        case 'notifications/initialized':
        case 'notifications/cancelled':
            return null; // notifications get no response

        case 'ping':
            return mcp_result($id, (object)[]);

        case 'tools/list':
            $defs = mcp_tool_defs();
            if (!ykanIsOwner() || !empty($GLOBALS['mcpBoardOnly'])) $defs = array_values(array_filter($defs, fn($t) => in_array($t['name'], MCP_USER_TOOLS, true)));
            return mcp_result($id, ['tools' => $defs]);

        case 'tools/call':
            $name = $params['name'] ?? '';
            $args = $params['arguments'] ?? [];
            $what = mcp_activity_text($name, is_array($args) ? $args : []);
            try {
                $text = mcp_run_tool($name, is_array($args) ? $args : []);
                mcp_activity($what . ' → ok');
                return mcp_result($id, ['content' => [['type' => 'text', 'text' => $text]]]);
            } catch (McpError $e) {
                mcp_activity($what . ' → ' . $e->getMessage(), false);
                return mcp_result($id, ['content' => [['type' => 'text', 'text' => 'Error: ' . $e->getMessage()]], 'isError' => true]);
            } catch (Throwable $e) {
                mcp_activity($what . ' → errore del server', false);
                return mcp_result($id, ['content' => [['type' => 'text', 'text' => 'Server error: ' . $e->getMessage()]], 'isError' => true]);
            }
    }

    if ($isNotification) return null;
    return mcp_rpc_error($id, -32601, "Method not found: $method");
}

// ---- Read + dispatch the request body ----------------------------------------
$body = json_decode(file_get_contents('php://input'), true);

if (!is_array($body)) {
    echo json_encode(mcp_rpc_error(null, -32700, 'Parse error'));
    exit;
}

// Support JSON-RPC batch (array of messages) and single messages.
$isBatch = array_is_list($body) && $body !== [];
$messages = $isBatch ? $body : [$body];
$responses = [];
foreach ($messages as $m) {
    if (!is_array($m)) continue;
    $r = mcp_handle($m);
    if ($r !== null) $responses[] = $r;
}

if (!$responses) { http_response_code(202); exit; } // only notifications
echo json_encode($isBatch ? $responses : $responses[0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
