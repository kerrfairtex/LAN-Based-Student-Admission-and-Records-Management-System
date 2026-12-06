# AGENTS.md

Operational notes for **deployers, maintainers, and AI agents** working
on TRAC JHS SARMS. The user-facing Quick Start is in `README.md`; this
file is the source of truth for environment-specific behavior.

## Repository conventions

- **Single source of truth for credentials:** README.md "Seed accounts"
  table. Both seed passwords are committed to `database/schema.sql` (bcrypt
  hashes verified). Do not change one without updating the other.
- **Single source of truth for table count:** README.md "Database schema"
  section (15 tables). If you add a table, update both this file's
  inventory and the README.
- **Embedded Postgres port:** 5433. Render Postgres port: 5432. Supabase
  pooler port: 6543. Never mix these up.
- **Public landing design source of truth:** `templates/landing.html`.
  Edit the template; do not duplicate the markup into `index.php`.
- **No CDNs.** The app must work on a LAN with no internet: Bootstrap
  5.3.3, Bootstrap Icons 1.11.3 and the Inter/Fraunces fonts are
  vendored in `assets/vendor/` (sources, licenses and update steps in
  `assets/vendor/README.md`). The CSP in `config/app.php` and
  `.htaccess` allows only `'self'`, so a new external `<link>`/`<script>`
  will be blocked by browsers; vendor it instead.

## Cursor Cloud / Termux / Linux dev setup

PHP 8.1+ and PostgreSQL client tools (`pg_ctl`, `initdb`, `psql`,
`pg_isready`) are required. No Composer, no npm.

```bash
bash tools/dev-up.sh
```

`tools/dev-up.sh` → `tools/dev-up.php` is the cross-platform single source
of truth for the local bootstrap. It:
- creates `.pgdata/` (gitignored) if missing,
- starts an embedded Postgres on 5433,
- imports `database/schema.sql` via `psql -f` (Postgres handles PL/pgSQL
  function bodies correctly — the previous PHP-side statement splitter
  was buggy on `$$ ... $$`),
- exports `DB_*` env to the dev server child process,
- exec's `php -S 0.0.0.0:8000 tools/router.php` so the LAN can reach it.

`tools/router.php` is **required** on the built-in server: `php -S`
ignores `.htaccess`, so without the router `backups/*.sql`,
`uploads/*.csv` (learner PII), `.env` and `config/` are downloadable by
anyone on the LAN. The router mirrors the `.htaccess` deny list — keep
the two in sync when adding a private directory.

`tools/dev-up.cmd` is the Windows shim that calls the same PHP file.

### Why port 5433 (not 6543)

The embedded cluster is started with `pg_ctl -o "-p 5433"`, which
overrides the `port = 6543` that `initdb` writes into the generated
`postgresql.conf`. Port 6543 is the Supabase pooler port and is
documented in the README/AGENTS historic context, but **local dev
always uses 5433**. Render production uses 5432.

### `dev-up.php` does NOT assume port 5433 is "ours"

If a foreign Postgres is already answering on 5433 when you run
`dev-up.php`, it will detect that and print a warning, then either
proceed (assuming it's a leftover from a prior session) or fail
loudly. If you have system Postgres on 5433 and don't want collisions,
edit `DB_PORT` in `tools/dev-up.php` to e.g. 5434.

## Database

- **Driver:** PostgreSQL (PHP DSN uses `pgsql:`). Connection is
  centralized in `config/database.php` and reads `DB_HOST` / `DB_PORT` /
  `DB_NAME` / `DB_USER` / `DB_PASS` / `DB_SCHEMA` / `DB_SSLMODE` from env.
- **Schema + seed data:** `database/schema.sql`. Tables live under
  `trac_jhs_sarms.<table>`; the connection sets `search_path` so
  unqualified names resolve there.
- **Migrations:** `database/migrations/` is upgrade-only.
  `002_phase2.sql` and `003_lis_csv.sql` are MySQL-flavored (do not run
  on fresh Postgres). `004_audit_retention.sql` through
  `008_must_change_password.sql` are Postgres and are already folded
  into `schema.sql`; run them only to upgrade an
  existing database. Production shares its Supabase database with other
  projects' schemas (including `public`), so every migration statement
  must be qualified with `trac_jhs_sarms.` — never rely on
  `search_path`.

## Render production

- **Service:** `trac-jhs-sarms` (render.yaml provisions a Docker web
  service with `php:8.3-apache` + persistent disk at
  `/var/www/html/storage`).
- **Database:** managed Postgres on Render (`DB_PORT=5432`,
  `DB_SSLMODE=require`).
- **Healthcheck:** `/healthcheck.php` — returns 200 + JSON body with
  `db: reachable | unreachable`.
- **Deploys:** `render.yaml` sets `autoDeploy: false`; deployments are
  triggered via Render dashboard or GitHub Actions.

## Database maintenance

- **Backup / restore** live in `includes/backup.php` (used by
  `modules/admin/backup.php` and `restore.php`). Dumps are data only,
  format 2: one `TRUNCATE ... RESTART IDENTITY` over all tables,
  INSERTs in foreign-key order, `setval()` for identity columns,
  schema-qualified names, no `BEGIN`/`COMMIT` in the file. The app
  restores in one transaction after saving a safety backup; it refuses
  format-1 files (pre-2026-12, alphabetical `TRUNCATE ... CASCADE`,
  which destroyed child rows), other schemas and files containing
  transaction control. `app_sessions` is never dumped or restored.
  Manual restore of a format-2 file:
  `psql --single-transaction -v ON_ERROR_STOP=1 -f FILE`.
  If you add a table, nothing to change: the table list and order come
  from the catalog.

- **Audit retention** — `trac_jhs_sarms.purge_old_audit_logs()` deletes
  `audit_logs` rows older than `app_settings.audit_retention_days`
  (default 1825 = 5 years). Invoke manually from `psql`, via cron, or
  wire it into a Render scheduled job. Each run logs a NOTICE with the
  deleted count. To override the window per institution:
  `UPDATE app_settings SET setting_value = '3650' WHERE setting_key =
  'audit_retention_days';`

## Security

- `.user.ini` declares `display_errors = 0` but is **only honored on
  CGI/FastCGI/FPM PHP** (not Apache mod_php, which Render uses). In
  production, `display_errors` must also be turned off via the PHP
  config or the Apache/PHP-FPM ini. See audit §3.3 for the current
  live exposure of PHP warnings in HTML.
- Committed seed passwords (`Registrar@2026`, `Encoder@2026`) are
  public in this repo. `includes/auth.php` forces a password change on
  any sign-in that uses them (`KNOWN_PUBLIC_PASSWORDS`), and after a
  registrar creates a user or resets a password
  (`users.must_change_password`, migration 008). Password policy lives
  in `password_policy_errors()`.
- Logout is POST + CSRF only (`auth/logout.php`); never link to it with
  a plain `<a href>`.
- `require_login()` re-reads the user row on every request, so
  disabling a user or changing their role takes effect immediately.
- Inline `confirm()` messages that include user data must be built with
  `json_encode(..., JSON_HEX_*)` then `e()` — `e()` alone is not safe
  inside a JS string in an HTML attribute.
- **LAN-only mode** (`includes/network_access.php`, toggled in Admin →
  Settings, stored as `app_settings.lan_only_mode`): `config/app.php`
  calls `enforce_lan_only_mode()` on every request. A request counts as
  LAN only if `REMOTE_ADDR` **and every address in the forwarding
  headers** (X-Forwarded-For, X-Real-IP, CF-Connecting-IP,
  True-Client-IP, Forwarded) are private — clients can add fake entries
  but not remove the one a proxy appends. A reverse proxy that does not
  append X-Forwarded-For would make every request look like LAN.
  Exempt: CLI and `/healthcheck.php`. Turning it ON is refused unless
  the registrar's own request is from the LAN. Emergency off:
  `LAN_ONLY_FORCE_OFF=1` env var. No schema change (missing row = off).
- See `.htaccess` for path-deny and security-header rules. The
  PHP-built-in dev server ignores `.htaccess`; live's Apache enforces
  them.

## Known live issues (carryover from 2026-09-05 audit)

- ~~`modules/admin/backup.php` exposes PHP warnings on live~~ —
  resolved 2026-12: the page no longer touches the local `backups/`
  directory (it used `filesize()` on a path that never held the files);
  everything goes through `includes/storage.php`.
- ~~`modules/admin/download_backup.php` returns 404 on live~~ —
  resolved: on 2026-12-06 it answered 302 (redirect to sign-in) on live,
  so the file is deployed. The signed-in download itself is not yet
  re-verified on live.
- Keep internal issue notes out of `docs/USER_GUIDE.md`: it is rendered
  publicly at `/user-guidelines`.

## Lint / test

- No automated test suite. Lint PHP with `php -l <file>`.
- All committed PHP files pass `php -l` as of 2026-09-05.