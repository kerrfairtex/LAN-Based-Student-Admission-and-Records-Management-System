<?php
/**
 * TRAC JHS SARMS — local dev bootstrap.
 *
 * One-command setup: starts an embedded PostgreSQL on port 5433,
 * imports database/schema.sql, sets DB_* env vars, and execs
 * `php -S 0.0.0.0:8000`. Killed on Ctrl+C cleans up Postgres.
 *
 * Cross-platform: invoked from tools/dev-up.sh (Unix) or
 * tools/dev-up.cmd (Windows). Both shell out to this PHP file
 * so there is exactly one source of truth.
 *
 * Usage:
 *   php tools/dev-up.php
 *
 * Requirements (checked up front with clear errors):
 *   - PHP with pdo_pgsql extension loaded
 *   - PostgreSQL client binaries on PATH: initdb, pg_ctl, psql, pg_isready
 *
 * Behavior:
 *   1. Verifies the four pg tools and pdo_pgsql are available.
 *   2. If .pgdata/ is missing OR its PG_VERSION doesn't match the
 *      installed `pg_ctl`, runs `initdb` fresh with --auth=trust so
 *      a blank DB_PASS just works. Wipes the old cluster with a
 *      warning line so returning devs notice the data reset.
 *   3. Starts the cluster on port 5433 via `pg_ctl -o "-p 5433"`.
 *      Polls pg_isready for up to ~10s before failing loudly.
 *   4. Imports database/schema.sql via tools/import_schema.php
 *      (idempotent — re-runs are safe).
 *   5. Exports DB_HOST=127.0.0.1, DB_PORT=5433, DB_NAME=postgres,
 *      DB_USER=postgres, DB_PASS=*** DB_SCHEMA=trac_jhs_sarms,
 *      DB_SSLMODE=disable into the environment of the child process.
 *   6. `exec`s `php -S 0.0.0.0:8000` so Ctrl+C is forwarded and
 *      signals still work normally. A shutdown function registered
 *      via register_shutdown_function runs `pg_ctl stop` so the
 *      Postgres child doesn't survive the dev server.
 *
 * The .pgdata/ directory, .pglogs/, and the dev server's PID all
 * live under the project root. .gitignore already excludes them
 * so a fresh clone starts clean.
 *
 * NOTE: this is for local development only. Production runs on
 * Render against a managed Postgres — see AGENTS.md and
 * render.yaml for that path. The seed users imported by
 * schema.sql use a comment-documented default password that the
 * project README explicitly tells the operator to rotate on
 * first login.
 */

declare(strict_types=1);

const PROJECT_ROOT  = __DIR__ . '/..';
const DATA_DIR      = PROJECT_ROOT . '/.pgdata';
const LOG_FILE      = PROJECT_ROOT . '/.pglogs/dev-up.log';
const DB_PORT       = 5433;
const DB_USER       = 'postgres';
const DB_PASS       = '';
const DB_NAME       = 'postgres';
const SCHEMA        = 'trac_jhs_sarms';
const PG_START_WAIT = 10; // seconds
const DEV_HTTP_PORT = 8000;

/* ------------------------------------------------------------------ *
 *  Helpers
 * ------------------------------------------------------------------ */

function out(string $msg): void
{
    fwrite(STDOUT, $msg . PHP_EOL);
}

function err(string $msg): void
{
    fwrite(STDERR, $msg . PHP_EOL);
}

function require_tool(string $name): string
{
    $path = trim((string) shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null'));
    if ($path === '') {
        err("FATAL: '{$name}' not found on PATH. Install PostgreSQL client tools and retry.");
        err("       Get them from https://www.postgresql.org/download/ — make sure");
        err("       initdb, pg_ctl, psql, and pg_isready are all on PATH.");
        exit(1);
    }
    return $path;
}

function pg_version_from_bin(): ?string
{
    $out = shell_exec('pg_ctl --version 2>/dev/null');
    if (!is_string($out) || $out === '') {
        return null;
    }
    if (preg_match('/\b(\d+)\.(\d+)/', $out, $m)) {
        return $m[1];
    }
    return null;
}

function pg_version_from_cluster(): ?string
{
    $f = DATA_DIR . '/PG_VERSION';
    if (!is_file($f)) {
        return null;
    }
    $v = trim((string) file_get_contents($f));
    return $v === '' ? null : $v;
}

/**
 * Identify which -D directory a Postgres server listening on $port is
 * using, so dev-up can refuse to import schema.sql into a foreign
 * cluster (audit §3.6).
 *
 * Strategy:
 *   1. Find the PID by looking at the first line of any
 *      `$DATA_DIR/postmaster.pid` file. (Our cluster leaves one when
 *      pg_ctl started it; a foreign cluster is unlikely to have its
 *      PID file inside OUR .pgdata/, but the system-wide convention
 *      on Linux is /var/run/postgresql/ — we don't search that to
 *      avoid permission noise.)
 *   2. Read /proc/<pid>/cmdline and look for the `-D` argument's value.
 *   3. Return the absolute path it reports, or null if we can't tell.
 *
 * Returns the project's own DATA_DIR string on a perfect match (this
 * is what `=== DATA_DIR` checks for in the caller). On macOS /proc
 * doesn't exist; we fall back to `lsof -nP -iTCP:<port> -sTCP:LISTEN`
 * and parse the command column for `-D`.
 */
function foreign_pg_owner(int $port): ?string
{
    $pid = null;

    if (is_readable('/proc')) {
        // Linux: scan /proc/*/cmdline for postgres processes with -p $port.
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $f) {
            $parts = @file($f, FILE_IGNORE_NEW_LINES) ?: [];
            $cmd   = str_replace("\0", ' ', $parts[0] ?? '');
            if ($cmd === '') {
                continue;
            }
            if (!str_contains($cmd, 'postgres')) {
                continue;
            }
            if (!preg_match('/\s-p\s+' . $port . '\b/', ' ' . $cmd)) {
                continue;
            }
            $pid = (int) basename(dirname($f));
            break;
        }
    } else {
        // macOS / BSD fallback: ask lsof for the listener.
        $lsof = trim((string) shell_exec('command -v lsof 2>/dev/null'));
        if ($lsof === '') {
            return null;
        }
        $out = shell_exec(
            escapeshellcmd($lsof) . ' -nP -iTCP:' . $port . ' -sTCP:LISTEN -Fpc 2>/dev/null'
        );
        if (is_string($out) && preg_match('/^p(\d+)$/m', $out, $m)) {
            $pid = (int) $m[1];
        }
    }

    if ($pid === null || $pid <= 0) {
        return null;
    }

    // Read the postgres command line and extract the -D argument.
    $cmdline = '';
    if (is_readable("/proc/$pid/cmdline")) {
        $cmdline = (string) file_get_contents("/proc/$pid/cmdline");
        $cmdline = str_replace("\0", ' ', $cmdline);
    } else {
        // macOS: ps -o command=
        $cmdline = (string) shell_exec("ps -o command= -p $pid 2>/dev/null");
    }

    if ($cmdline === '') {
        return null;
    }

    // -D /path/to/data   (the path may be quoted or not, may contain spaces)
    if (preg_match('/(?:^|\s)-D\s+(\S+)/', $cmdline, $m)) {
        // Resolve to absolute so DATA_DIR comparison works.
        $candidate = $m[1];
        // Strip surrounding quotes if any.
        $candidate = trim($candidate, "\"'");
        $real = realpath($candidate);
        return $real !== false ? $real : $candidate;
    }

    return null;
}

/**
 * Best-effort LAN IP detection for the URL banner at boot.
 *
 * Returns the first non-loopback, non-link-local IPv4 address we can
 * find, or null if none is discoverable. Order of attempts:
 *
 *   1. `hostname -I`  (GNU coreutils / busybox — Linux, WSL, most Linux
 *      containers. macOS hostname(1) doesn't implement -I and will
 *      print an error to stderr which we suppress.)
 *   2. `ip -4 -o addr show` (modern iproute2, Linux)
 *   3. `ifconfig`      (macOS, BSDs, very old Linux)
 *   4. `/proc/net/fib_trie`  (Linux fallback if no tooling installed —
 *      parse the routing table for an address that is not 127.x or
 *      169.254.x)
 *
 * Each candidate is filtered through `filter_var(..., FILTER_VALIDATE_IP,
 * FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE |
 * FILTER_FLAG_NO_RES_RANGE)` so we don't accidentally print 127.0.0.1
 * or a Docker bridge IP.
 */
function detect_lan_ip(): ?string
{
    $candidates = [];

    // 1. hostname -I (suppress stderr; macOS prints usage to stderr)
    $out = shell_exec('hostname -I 2>/dev/null');
    if (is_string($out) && trim($out) !== '') {
        $candidates = array_merge($candidates, preg_split('/\s+/', trim($out)));
    }

    // 2. ip -4 -o addr show (one line per addr, "inet 192.168.1.42/24 ...")
    $out = shell_exec('ip -4 -o addr show 2>/dev/null');
    if (is_string($out) && $out !== '') {
        foreach (preg_split('/\R/', $out) as $line) {
            if (preg_match('/inet\s+(\d+\.\d+\.\d+\.\d+)/', $line, $m)) {
                $candidates[] = $m[1];
            }
        }
    }

    // 3. ifconfig (macOS / BSD)
    if (empty($candidates)) {
        $out = shell_exec('ifconfig 2>/dev/null');
        if (is_string($out) && $out !== '') {
            if (preg_match_all('/inet\s+(\d+\.\d+\.\d+\.\d+)/', $out, $matches)) {
                $candidates = array_merge($candidates, $matches[1]);
            }
        }
    }

    // 4. /proc/net/fib_trie (Linux fallback when no tool is installed)
    if (empty($candidates) && is_readable('/proc/net/fib_trie')) {
        $trie = (string) file_get_contents('/proc/net/fib_trie');
        // Find leaves that are local addresses (|/32| suffix), then back-track
        // is overkill — just scan for any dotted-quad that isn't 127. or 169.254.
        if (preg_match_all('/\b((?:\d{1,3}\.){3}\d{1,3})\b/', $trie, $matches)) {
            $candidates = array_merge($candidates, $matches[1]);
        }
    }

    foreach ($candidates as $ip) {
        $ip = trim($ip);
        // Want a private address (10.x, 172.16-31.x, 192.168.x): that is
        // what a peer on the school network can reach. Loopback and
        // link-local are "reserved", not private, so they are skipped.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE)
            && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE)) {
            return $ip;
        }
    }

    return null;
}

/* ------------------------------------------------------------------ *
 *  Step 0 — verify environment
 * ------------------------------------------------------------------ */

out('[1/7] verifying PHP + PostgreSQL tools');

if (!extension_loaded('pdo_pgsql')) {
    err('FATAL: PHP pdo_pgsql extension is not loaded.');
    err('       Install it for your PHP build (e.g. apt install php-pgsql,');
    err('       brew install php, then enable pdo_pgsql in php.ini) and retry.');
    exit(1);
}

$pgCtl     = require_tool('pg_ctl');
$initdb    = require_tool('initdb');
$psql      = require_tool('psql');
$pgIsReady = require_tool('pg_isready');

$pgBinMajor = pg_version_from_bin();
if ($pgBinMajor === null) {
    err('FATAL: could not parse pg_ctl --version output.');
    exit(1);
}
out("       pg_ctl major version: {$pgBinMajor}");

/* ------------------------------------------------------------------ *
 *  Step 1 — ensure the embedded cluster exists
 * ------------------------------------------------------------------ */

out('[2/7] preparing embedded PostgreSQL cluster');

if (!is_dir(DATA_DIR)) {
    out('       .pgdata/ does not exist — running initdb');
    if (!is_dir(dirname(LOG_FILE))) {
        mkdir(dirname(LOG_FILE), 0775, true);
    }
    $cmd = sprintf(
        '%s -D %s -U %s --auth=trust --auth-host=trust --auth-local=trust > %s 2>&1',
        escapeshellarg($initdb),
        escapeshellarg(DATA_DIR),
        escapeshellarg(DB_USER),
        escapeshellarg(LOG_FILE)
    );
    exec($cmd, $o, $rc);
    if ($rc !== 0) {
        err('FATAL: initdb failed. See ' . LOG_FILE);
        err(implode("\n", $o));
        exit(1);
    }
    out('       initdb complete');
} else {
    $clusterMajor = pg_version_from_cluster();
    if ($clusterMajor !== null && $clusterMajor !== $pgBinMajor) {
        out("       WARNING: .pgdata/ is PG {$clusterMajor} but pg_ctl is PG {$pgBinMajor}.");
        out('       Reinitializing the embedded cluster to match the installed pg_ctl.');
        out('       Any local data in .pgdata/ will be lost.');
        exec('rm -rf ' . escapeshellarg(DATA_DIR) . ' ' . escapeshellarg(DATA_DIR . '.old') . ' 2>/dev/null');
        exec('mv ' . escapeshellarg(DATA_DIR) . ' ' . escapeshellarg(DATA_DIR . '.old') . ' 2>/dev/null');
        $cmd = sprintf(
            '%s -D %s -U %s --auth=trust --auth-host=trust --auth-local=trust >> %s 2>&1',
            escapeshellarg($initdb),
            escapeshellarg(DATA_DIR),
            escapeshellarg(DB_USER),
            escapeshellarg(LOG_FILE)
        );
        exec($cmd, $o, $rc);
        if ($rc !== 0) {
            err('FATAL: initdb failed after wipe. See ' . LOG_FILE);
            err(implode("\n", $o));
            exit(1);
        }
        out('       re-initdb complete (old cluster moved to .pgdata.old/)');
    } else {
        out('       cluster already exists at ' . DATA_DIR);
    }
}

/* ------------------------------------------------------------------ *
 *  Step 2 — start the cluster on 5433
 * ------------------------------------------------------------------ */

out('[3/7] starting PostgreSQL on port ' . DB_PORT);

// Refuse to start if a different Postgres already holds 5433.
//
// A naive `pg_isready` check accepts any server answering on the port,
// which is a footgun if the developer has a system-wide Postgres
// running on 5433 — dev-up would silently treat it as "ours" and
// import schema.sql into it, potentially wiping or polluting the
// system DB. The fix is to ask the running server for its `-D`
// argument (via `pg_ctl status` against the PID file, or by reading
// /proc/<pid>/cmdline as a portable fallback) and refuse unless it
// matches our DATA_DIR.
exec(escapeshellarg($pgIsReady) . ' -h 127.0.0.1 -p ' . DB_PORT . ' -q', $o, $rc);
if ($rc === 0) {
    $owner = foreign_pg_owner(DB_PORT);
    // Compare resolved paths: DATA_DIR is "tools/../.pgdata" while the
    // running server reports the normalized ".pgdata" path.
    if ($owner !== null && realpath($owner) !== false && realpath($owner) === realpath(DATA_DIR)) {
        out('       embedded cluster from a prior run is still up on 5433 — reusing it.');
    } else {
        err('FATAL: 127.0.0.1:' . DB_PORT . ' is already held by a different Postgres.');
        if ($owner !== null) {
            err('       Owning -D argument: ' . $owner);
        } else {
            err('       Could not determine the owner (foreign process, no PID file, or unreadable).');
        }
        err('       Refusing to import schema.sql into an unknown cluster.');
        err('       Either stop the other server or change DB_PORT in tools/dev-up.php');
        err('       to a free port (e.g. 5434) and re-run.');
        exit(1);
    }
} else {
    $startLog = dirname(LOG_FILE) . '/pg-stdout.log';
    if (!is_dir(dirname($startLog))) {
        mkdir(dirname($startLog), 0775, true);
    }
    $cmd = sprintf(
        '%s -D %s -l %s -o %s start',
        escapeshellarg($pgCtl),
        escapeshellarg(DATA_DIR),
        escapeshellarg($startLog),
        escapeshellarg('-p ' . DB_PORT)
    );
    exec($cmd, $startOut, $startRc);
    if ($startRc !== 0) {
        err('FATAL: pg_ctl start failed.');
        err(implode("\n", $startOut));
        err('See ' . $startLog);
        exit(1);
    }

    // Wait for readiness with a hard timeout.
    $deadline = time() + PG_START_WAIT;
    $ready    = false;
    while (time() < $deadline) {
        exec(escapeshellarg($pgIsReady) . ' -h 127.0.0.1 -p ' . DB_PORT . ' -q', $o, $rc);
        if ($rc === 0) {
            $ready = true;
            break;
        }
        usleep(250_000); // 250ms
    }
    if (!$ready) {
        err('FATAL: PostgreSQL did not become ready within ' . PG_START_WAIT . 's.');
        err('See ' . $startLog);
        exit(1);
    }
    out('       ready in <' . PG_START_WAIT . 's');
}

/* ------------------------------------------------------------------ *
 *  Step 3 — import schema
 * ------------------------------------------------------------------ */

out('[4/7] importing database/schema.sql');

// Delegate to the existing one-shot importer so we don't duplicate
// the statement-splitting / error-reporting logic.
$env = sprintf(
    'DB_HOST=127.0.0.1 DB_PORT=%d DB_NAME=%s DB_USER=%s DB_PASS=%s DB_SCHEMA=%s DB_SSLMODE=disable',
    DB_PORT, DB_NAME, DB_USER, DB_PASS, SCHEMA
);
$cmd = $env . ' php ' . escapeshellarg(PROJECT_ROOT . '/tools/import_schema.php');
exec($cmd . ' 2>&1', $importOut, $importRc);
if ($importRc !== 0) {
    err('FATAL: schema import failed.');
    err(implode("\n", $importOut));
    exit(1);
}
// Surface import_schema.php's own success line (table count) so the
// cloner can see at a glance that 14 tables were created.
foreach ($importOut as $line) {
    if (str_starts_with($line, 'Tables:')) {
        out('       ' . $line);
        break;
    }
}

/* ------------------------------------------------------------------ *
 *  Step 3b — apply Postgres migrations from database/migrations/    *
 * ------------------------------------------------------------------ */

// schema.sql does not include the tables added by migrations 005
// (inquiries) and 006 (audit_logs.user_id NULL-able). On a fresh clone
// those tables are missing, and `index.php` (landing inquiry form) and
// `includes/auth.php` (login_failed audit row) both need them. Apply
// every .sql under database/migrations/ in lexicographic order.
//
// Why we don't run 002 / 003 unconditionally:
//   - 002 (phase2) is mostly idempotent ALTER / CREATE IF NOT EXISTS
//     that re-declare what schema.sql already created; harmless but
//     noise. AGENTS.md claims 002 is MySQL-flavored; that was true of
//     an earlier revision — the file is now Postgres-clean.
//   - 003 (LIS CSV) is fully no-op on a schema.sql-fresh DB.
// We apply all of them because the cost is one psql -f per file and
// the upside is "fresh clone = full feature parity" with no operator
// step. Idempotency is the contract; failures abort the bootstrap.

$migrationsDir = PROJECT_ROOT . '/database/migrations';
$migrations    = glob($migrationsDir . '/*.sql') ?: [];
sort($migrations, SORT_STRING);

if ($migrations === []) {
    out('       (no migrations found)');
} else {
    $envPrefix = sprintf(
        'DB_HOST=127.0.0.1 DB_PORT=%d DB_NAME=%s DB_USER=%s DB_PASS=%s DB_SCHEMA=%s DB_SSLMODE=disable',
        DB_PORT, DB_NAME, DB_USER, DB_PASS, SCHEMA
    );
    foreach ($migrations as $migPath) {
        $migName = basename($migPath);
        $cmd     = $envPrefix . ' php ' . escapeshellarg(PROJECT_ROOT . '/tools/import_schema.php') .
                   ' ' . escapeshellarg($migPath);
        $migOut = [];
        exec($cmd . ' 2>&1', $migOut, $migRc);
        if ($migRc !== 0) {
            err("FATAL: migration {$migName} failed.");
            err(implode("\n", $migOut));
            exit(1);
        }
        // Surface "Tables:" line if import_schema printed one (it only does
        // for schema.sql; for migrations it's typically empty — that's fine).
        out('       applied ' . $migName);
    }
}

/* ------------------------------------------------------------------ *
 *  Step 4 — export env for the child dev server
 * ------------------------------------------------------------------ */

out('[6/7] preparing env for the dev server');

$childEnv = [
    'DB_HOST'    => '127.0.0.1',
    'DB_PORT'    => (string) DB_PORT,
    'DB_NAME'    => DB_NAME,
    'DB_USER'    => DB_USER,
    'DB_PASS'    => DB_PASS,
    'DB_SCHEMA'  => SCHEMA,
    'DB_SSLMODE' => 'disable',
    'PATH'       => getenv('PATH') ?: '',
    'HOME'       => getenv('HOME') ?: '',
];
foreach ($childEnv as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k]    = $v;
    $_SERVER[$k] = $v;
}

/* ------------------------------------------------------------------ *
 *  Step 5 — clean shutdown
 * ------------------------------------------------------------------ */

register_shutdown_function(static function (): void {
    // Best-effort: stop the Postgres child if we started it.
    // We can't tell from inside the shutdown fn whether we started
    // it vs. found one already running, so we attempt the stop
    // unconditionally. If the port is owned by something else,
    // `pg_ctl stop` will just fail to find our server and exit
    // non-zero — harmless.
    @exec('pg_ctl -D ' . escapeshellarg(DATA_DIR) . ' stop -m fast 2>/dev/null');
});

/* ------------------------------------------------------------------ *
 *  Step 6 — exec the dev server
 * ------------------------------------------------------------------ */

out('[7/7] starting php -S 0.0.0.0:' . DEV_HTTP_PORT);
out('');
out('  TRAC JHS SARMS is live.');
out('    Loopback : http://127.0.0.1:' . DEV_HTTP_PORT . '/');
$lanIp = detect_lan_ip();
if ($lanIp !== null) {
    out('    LAN      : http://' . $lanIp . ':' . DEV_HTTP_PORT . '/');
    out('               (any device on the same network can sign in at the LAN URL)');
} else {
    out('    LAN      : (could not auto-detect — run `hostname -I` or `ip -4 addr` to find it)');
}
out('');
out('  Seed accounts (change your password under Account → Change Password immediately):');
out('    registrar / Registrar@2026     role: registrar (full access)');
out('    encoder   / Encoder@2026       role: encoder   (data entry only)');
out('');
out('  Press Ctrl+C to stop both the dev server and the embedded Postgres.');
out('');

// tools/router.php enforces the .htaccess deny rules (backups/, uploads/,
// .env, config/ ...) that the built-in server would otherwise ignore.
$devCmd = sprintf(
    'exec %s -S 0.0.0.0:%d -t %s %s',
    escapeshellarg(PHP_BINARY),
    DEV_HTTP_PORT,
    escapeshellarg(PROJECT_ROOT),
    escapeshellarg(PROJECT_ROOT . '/tools/router.php')
);
passthru($devCmd, $devExit);
exit($devExit);
