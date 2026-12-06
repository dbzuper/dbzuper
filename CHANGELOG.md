# Changelog

## 0.5.0 (2026-12-06)

- **Rename, duplicate, empty, drop and change the properties of tables**: a table's right-click menu in the workspace
  sidebar has Rename…, Duplicate…, Properties…, Empty… and Drop… on MySQL, MariaDB, PostgreSQL and SQLite (views get
  Rename… and Drop…; SQLite has no Properties…). Each dialog previews the exact SQL, with a Copy button. Empty and
  Drop need the table name typed. Drop is refused while other tables' foreign keys reference the table; so is Empty on
  MySQL, MariaDB and PostgreSQL, and on SQLite when the delete would cascade into or null another table (otherwise
  the delete just fails while rows reference it). Duplicate copies columns, indexes and rows (not triggers, nor on
  MySQL, MariaDB and PostgreSQL foreign keys or grants) with its own ID counter; Properties changes engine,
  collation, auto-increment and comment on MySQL and MariaDB, and comment and next ID on PostgreSQL. Open tabs follow
  a rename and close on a drop, and pins and layouts follow too. See the
  [user guide](docs/user-guide.md#managing-tables).

- **Create, rename, drop and change the collation of databases**: on a server connection without a fixed database
  (MySQL, MariaDB, PostgreSQL), the databases page has **New database** and a **⋯** menu per database with Rename…,
  Change collation… (MySQL/MariaDB) and Drop…. **New database…** is also in the workspace's database switcher and the
  command palette. Each dialog previews the exact SQL, with a Copy button. Drop needs the name typed and is refused
  while a backup, restore or rename runs, and on PostgreSQL while other sessions are connected. MySQL and MariaDB
  rename moves the tables and rebuilds views, triggers, routines and events, with pre-checks, a 10-second lock wait,
  automatic undo on failure and an Interrupted banner with copyable definitions; layouts, pins and history follow the
  rename. See the [user guide](docs/user-guide.md#managing-databases).

## 0.4.2 (2026-11-24)

- **Choose structure and data per table in a backup**: under Tables → Choose…, each ticked table can be backed up as
  Structure + data, Structure only or Data only. A mix runs natively with `pg_dump` and `mariadb-dump` when it only
  combines Structure + data and Structure only; otherwise it uses the built-in method, and the dialog warns before a
  backup of about 1 million rows or more that would be slower. Data only tables are added to an existing table on
  restore. See the [user guide](docs/user-guide.md#backing-up).

## 0.4.1 (2026-11-24)

- **`composer start` runs the background workers**: without Docker, `composer start` now runs
  `php artisan dbzuper:start`, which serves the app with one backup/restore worker and the default queue, restarts a
  worker that exits, and stops them with the server, so backups and restores work without extra setup
  (`--transfer-workers`, `--host` and `--port` to change it). The README no longer says no worker is needed, and
  [self-hosting](docs/self-hosting.md#upgrades) lists the upgrade steps without Docker, including
  `php artisan migrate --force`.

## 0.4.0 (2026-11-23)

- **Back up and restore databases**: **Backup & restore** in the workspace header (or "Back up database…" / "Restore
  from file…" in the command palette) downloads the open database as a `.sql` or `.sql.gz` file, with all or chosen
  tables, structure and/or data, and restores such a file into it. Both run in background workers with progress and
  cancel, so multi-GB databases work. Native tools (`mysqldump`, `mariadb-dump`, `pg_dump`, `mysql`, `mariadb`,
  `psql`) are used when a compatible version is found, and DBZuper's built-in method otherwise; the dialog and the file
  header say what the built-in method leaves out. Restores always go into the open database (`USE`, `CREATE DATABASE`
  and `\connect` are removed), need the database name typed to confirm, are all-or-nothing on PostgreSQL and SQLite,
  and refuse client commands such as psql `\!`. Uploads go in 4 MB pieces and resume after a dropped connection; backups
  stay downloadable for 24 hours. See the [user guide](docs/user-guide.md#backup--restore).
- **Docker image**: now includes `pg_dump`/`psql` 18, `mariadb-dump`/`mariadb`, and MySQL 8.4's `mysqldump`/`mysql`
  (linux/amd64 only; on arm64 MySQL servers use the built-in method), and starts two backup/restore workers
  (`DBZUPER_TRANSFER_WORKERS`) and one default-queue worker next to the web server, restarting any that exit. On start
  it marks backups and restores cut off by a restart as failed (`php artisan dbzuper:transfers:recover`), so their
  database is free again; Compose now sets `hostname: dbzuper` for this (with `docker run`, add `--hostname dbzuper`).
  PHP's `post_max_size` is 16M in the image. Behind a reverse proxy, allow request bodies of at least 16 MB (nginx:
  `client_max_body_size 16m`). Outside Docker, run a transfer worker (`composer dev` already does):
  `php artisan queue:work transfers --queue=transfers --sleep=1 --tries=1 --timeout=0`. See
  [self-hosting](docs/self-hosting.md#backup-and-restore).
- **New settings**: `DBZUPER_TRANSFER_TTL`, `DBZUPER_TRANSFER_MAX_BYTES`, `DBZUPER_TRANSFER_UPLOAD_IDLE_MINUTES`,
  `DBZUPER_TRANSFER_RETRY_AFTER`, `DBZUPER_TRANSFER_WORKERS`, `DBZUPER_VERSION`, and `DBZUPER_*_PATH` to point at a
  specific native tool.

## 0.3.0 (2026-11-10)

- **Sign in automatically on your own computer**: `DBZUPER_AUTO_LOGIN=true` signs requests from this computer in as
  the administrator, with no login screen, for a private install only you can reach (laman sets it up). The setting
  alone does nothing: the web server must also pass a secret key as the server variable `DBZUPER_AUTO_LOGIN_KEY`
  (matching `DBZUPER_AUTO_LOGIN_HASH`), `APP_URL` must be a local address, and the request must come from loopback
  for a local name with no outside forwarding or tunnel headers. Copying the `.env` to a server therefore leaves it
  inert. Each automatic sign-in is logged, a refused one logs a warning (at most hourly), and the user menu shows
  "Signed in automatically" in place of Log out. Off by default.
- **Add connections from the command line**: `php artisan dbzuper:connection "Name" --driver=mariadb --username=root`
  saves a connection for the administrator, checked by the same rules as the connection form. `--if-missing` makes it
  safe to run again, and `--user=` picks another account.

## 0.2.0 (2026-10-30)

- **Password policy setting**: `DBZUPER_PASSWORD_POLICY=basic` relaxes account passwords to 8 characters with no
  breach check, for private local installs. The default stays `strong`.
- **Password reset without email**: `php artisan dbzuper:reset-password` sets a new password from the server, with
  `--reset-2fa` for lost two-factor codes. The login page's reset link now appears only when `MAIL_MAILER` is set
  up (it is `log` by default, which sends nothing); otherwise it asks you to contact the server admin.
- **Readable dropdowns in dark mode**: native select lists no longer show light text on a white list.
- **Self-hosting guide**: a step-by-step Docker Compose setup with `.env.docker`, where the volumes live and how to use
  a normal folder instead, and reaching databases on the same computer (host-bound users, firewalls, Docker inside
  WSL).

## 0.1.0 (2026-10-29): first public release

DBZuper is a self-hosted, visual database workspace for MySQL, MariaDB, PostgreSQL and SQLite: a Schema Universe
graph of every table and relationship, a SQL workspace with schema-aware autocompletion and confirm-before-write
safety, a data and record explorer, server-level connections, and one Docker image.

Highlights of the setup:

- **Published image** `ghcr.io/dbzuper/dbzuper` for linux/amd64 and linux/arm64: one `docker run`, no clone or build.
- **Setup code**: until the administrator exists, the setup screen asks for a one-time code printed in the server
  log, so a fresh install reachable on a network can't be claimed by someone else.
- **Try it with demo data**: one click on an empty install builds a sample SQLite database and opens it.
- **Databases on the Docker host**: the connection form explains `host.docker.internal` when you type `localhost`
  inside Docker, and the Compose file maps that name on Linux.
- **Dark by default**: new visitors get the dark theme; an appearance already chosen in the browser is kept.

### Not yet included

- **Import and export** of table data and query results.
- **Server-side query cancellation**: cancelling stops waiting for a query, but the database keeps running it until
  it finishes or reaches its time limit.
- **SSH tunnels**: connect to databases the DBZuper server can reach directly.

### Upgrading from a pre-release build

Builds from before the public release used the working name DBSuperb in their internal identifiers. Those are now
`dbzuper`, with no fallback to the old names:

- **Environment variables**: rename every `DBSUPERB_*` variable to `DBZUPER_*` (for example `DBSUPERB_SQLITE_PATHS`
  becomes `DBZUPER_SQLITE_PATHS`), in `.env` or `.env.docker`. Old names are ignored.
- **Artisan commands**: `dbsuperb:install` and `dbsuperb:demo-database` are now `dbzuper:install` and
  `dbzuper:demo-database`.
- **Docker volumes**: the Compose file now uses `dbzuper-storage` and `dbzuper-sqlite`. Your data is still in the old
  volumes; copy it across before starting the new version (Compose prefixes volume names with the project, often the
  directory name: check with `docker volume ls`):

      docker compose down
      docker run --rm -v <project>_dbsuperb-storage:/from -v <project>_dbzuper-storage:/to alpine cp -a /from/. /to/
      docker run --rm -v <project>_dbsuperb-sqlite:/from -v <project>_dbzuper-sqlite:/to alpine cp -a /from/. /to/
      docker compose up -d

    The `APP_KEY` lives in the storage volume, so saved connection passwords keep working once it is copied.

- **Browser preferences**: saved SQL tabs, layouts and grid settings start fresh (their storage keys were renamed).
