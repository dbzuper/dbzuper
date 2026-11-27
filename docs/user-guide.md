# DBZuper user guide

How the workspace behaves, screen by screen. For installing and running DBZuper see [self-hosting.md](self-hosting.md).

## Try it with demo data

On a fresh install with no connections, **Try it with demo data** builds a small commerce database in SQLite (users,
products, orders and their relationships) and opens it. It is an ordinary connection you can delete. The button needs an
allowed SQLite directory (`DBZUPER_SQLITE_PATHS`, `/data/sqlite` in the Docker image): the demo file is written there.

From the command line, `php artisan dbzuper:demo-database` writes the same database to `storage/app/demo/commerce.sqlite`
(add `--force` to re-create it).

## The Schema Universe

Open a connection to see its schema as a graph: tables are nodes (sized by row count), relationships are edges
(lighter edges are inferred from `*_id` naming), and colours mark clusters of related tables.

- Scroll to zoom: far out shows cluster names, mid-range shows table names, close up shows column cards.
- Hover to highlight neighbours, click to open the inspector, double-click to focus on a neighbourhood.
- Drag a table to pin it; layouts are saved per connection.
- ⌘K / Ctrl+K searches tables, columns and actions. Esc clears the path, focus, then selection.
- "Find path to…" in the inspector shows the relationship chain between two tables and a ready-to-copy JOIN.
- Large schemas: `php artisan dbzuper:demo-database storage/app/demo/large.sqlite --tables=2000` builds a test schema.
  Snapshots keep at most `DBZUPER_SCHEMA_MAX_OBJECTS` (default 5000) tables and views.

## SQL workspace

Open the SQL editor with Ctrl/⌘+J or the rail. It autocompletes tables, columns and foreign-key joins from the schema, and keeps tabs per connection.

- Tab indents inside the editor. To move focus out of it with the keyboard, press Ctrl+M (⌃⇧M on a Mac) to make Tab move focus, and press it again to switch back; the toolbar shows the shortcut.
- Run the statement at the cursor (or the selection) with Ctrl/⌘+Enter; run every statement with Ctrl/⌘+Shift+Enter (one connection, so transactions work across the batch).
- Each run uses a fresh connection, so a transaction only spans a single run: run `BEGIN … COMMIT` together. A transaction still open when a run ends is rolled back, and the results panel says so.
- Explain shows the query plan. It refuses `EXPLAIN ANALYZE` of writes, which would execute them.
- Writes, DDL and session statements need a confirm click. Destructive ones (`UPDATE`/`DELETE` without `WHERE`, `DROP`, `TRUNCATE`) need the target table (or the keyword, when there is no target) typed back. A statement naming several objects (`DROP TABLE a, b`, `TRUNCATE a, b`) needs all of them typed back as listed, separated by a comma and a space (`a, b`).
- Read-only connections refuse everything except reads and transactions, and re-assert read-only before every statement.
- Limits: the row limit defaults to 1,000 and goes up to 10,000, cells are cut at 4,000 characters, a batch response is capped at 20 MB, and statements have a timeout (`DBZUPER_QUERY_TIMEOUT`, default 15 seconds). The timeout covers every statement on MariaDB (`max_statement_time`) and PostgreSQL (`statement_timeout`), only `SELECT` statements on MySQL (`max_execution_time`), and nothing on SQLite, which runs in-process.
- Cancel stops waiting for the response; the server may still finish the statement.
- The SQL editor also works when the schema could not be loaded; only autocompletion is off until the schema loads.
- The Data tab in the inspector adds server-side filters, sorting (click a column header) and paging; "Open in SQL" opens the equivalent query in the editor. `contains`, `starts with` and `ends with` ignore case on every engine: PostgreSQL uses `ILIKE`, while MySQL, MariaDB and SQLite use `LIKE`, which is case-insensitive for ASCII with their default collations (a column with a case-sensitive or binary collation stays case-sensitive). Comparison operators (`=`, `≠`, `<`, `≤`, `>`, `≥`) need a value.
- History is kept per connection (rail > History) and across connections on `/history`, trimmed to `DBZUPER_HISTORY_KEEP` entries per connection (default 5000). SQL is stored as typed, except that the literal after `PASSWORD`, `IDENTIFIED BY` and `IDENTIFIED WITH … BY` (also `ENCRYPTED PASSWORD`) is replaced by `'***'`; still avoid putting other secrets in SQL on connections with history enabled.

## Record explorer

Follow a single row through its relationships. The Records view (rail > Records) shows each record as a card with a title, a few fields and one port per relationship; clicking a port adds the related records next to it.

- Open a record from the command palette (Ctrl/⌘+K, then `users 42`, or `product_tags 1, rgb` for a composite key), from a foreign-key cell, from the Data tab or a result row ("Open record").
- Ports: "Belongs to" ports open the parent record (disabled when the key is NULL); "Has many" ports show a record count, which stops at 10,000+. Inferred relationships are dashed and need "Show inferred" on.
- A has-many port adds the first 25 records and a "+N more" node, which offers "Add next 25" and "Open in Data tab".
- The trail is kept in the URL (`?r=…`), so it is shareable and works with the browser's Back and Forward. It holds at most 100 records.
- "Copy path as SQL" turns the path from the first record to the selected one into a `SELECT … JOIN … WHERE` query and opens it in a new "Record path" tab in the SQL dock. It does not run it; press Ctrl/⌘+Enter when you want the results.
- Tables without a primary key, views, and tables whose primary key is binary cannot be opened here; the explorer points you to the Data tab instead.
- The explorer is read-only. Its reads are generated by the app and are not stored in history.

## Backup & restore

Back up the open database to a `.sql` or `.sql.gz` file on your computer, or restore one into it: **Backup & restore**
in the workspace header, or "Back up database…" / "Restore from file…" in the command palette (Ctrl/⌘+K). On a server
connection it works on the selected database. Both run in the background, so a multi-GB database works too; the
dialog shows progress and can cancel. For setting up the background workers and native tools, see
[self-hosting.md](self-hosting.md#backup-and-restore).

### Backing up

- **Tables:** All, or Choose… to pick tables and views from a searchable list (grouped by schema on PostgreSQL). Triggers
  follow their table. Routines and events (MySQL/MariaDB) are only included with All.
- **Per table:** with Choose…, each ticked table has its own choice: Structure + data, Structure only or Data only.
  Views have no choice; they are included whenever the backup includes any structure. Triggers, indexes and
  constraints follow their table's structure, and **DROP** applies to the tables that include structure.
- **Include:** Structure, Data, or both. With Choose…, changing Include sets every ticked table (and tables ticked
  after) to that choice; a table's own choice can still change it afterwards. **Add DROP … IF EXISTS before each CREATE** is on by default, so the file
  restores over an existing copy.
- **Compress (.sql.gz)** gzips the file. The download is named `{database}-{YYYYMMDD-HHmmss}.sql[.gz]`.
- The file is kept for 24 hours (`DBZUPER_TRANSFER_TTL`), so a failed download can be retried. Recent backups are
  listed in the dialog until then.
- A backup reads one consistent snapshot, except MyISAM and Aria tables on MySQL/MariaDB, which are not transactional:
  they can change while the backup runs.
- PostgreSQL backups cover every non-system schema (not just the connection's schema), and leave out owners and
  privileges (`--no-owner --no-privileges`), so they restore under another login.
- Row-level security: a table with RLS policies can only be backed up by its owner or a role with `BYPASSRLS`; otherwise
  the backup fails instead of silently leaving rows out.
- A finished backup adds one entry to the connection's history ("Backup: …"), when history is on.

### Native or built-in

Each backup and restore uses one of two methods, shown under **Method**:

- **Native** runs the engine's own tools: `mysqldump`/`mysql` for MySQL, `mariadb-dump`/`mariadb` for MariaDB,
  `pg_dump`/`psql` for PostgreSQL. It is the default whenever a compatible tool is found, because it is faster and
  covers more than built-in (its own limits are below).
- **Built-in** is DBZuper's own exporter and importer, written in PHP. It always works and needs no tools.
- A tool is compatible when it comes from the same engine (MySQL's tools don't count for MariaDB, nor MariaDB's for
  MySQL) and, for PostgreSQL and MySQL, its version is at least the server's (`pg_dump` 18 dumps any server up to 18;
  `mysqldump` 8.4 dumps MySQL 5.7 to 8.4). For MariaDB any MariaDB tool from 10 on works. Otherwise the dialog says why
  ("pg_dump 16 found, server is 18 — using built-in") and uses built-in. You can always switch to built-in; native can't
  be forced.
- A mix of tables uses the built-in method unless the tool can do it in one run: `pg_dump` and `mariadb-dump` can mix
  Structure + data with Structure only, but MySQL's `mysqldump` can't, and no tool can mix in Data only tables. The
  Method line then says "This mix of tables needs the built-in method". When that is slower, and the tables that
  include data have an estimated 1 million rows or more, the dialog warns before you start, with **Back up anyway**
  and **Change tables**.
- SQLite always uses built-in, in both directions (it runs in-process, so a tool gains nothing).
- Native MySQL/MariaDB backups round `FLOAT` (single-precision) columns to 6 significant digits, a `mysqldump` limit.
  When the chosen tables have `FLOAT` columns the dialog warns; use built-in for exact values.
- Native MySQL/MariaDB backups with All leave out routines or events the login has no permission to read, and say so
  before you start.

What built-in leaves out (the dialog lists it before you start, and the file header repeats it):

- **MySQL/MariaDB:** stored procedures and functions, events, sequences (MariaDB), system-versioned history (MariaDB;
  only the current rows are kept).
- **PostgreSQL:** functions and procedures, triggers (they need their function), extensions, domains and composite
  types, materialized views, row-level security policies, rules, extended statistics, foreign tables, ownership and
  privileges, other table settings (replica identity, `CLUSTER ON`, column storage and statistics targets), and typed
  tables (restored as plain tables). Partitioned tables are included with their partitions.
- **SQLite:** nothing.

### Restoring

- Choose a `.sql` or `.sql.gz` file: a DBZuper backup, a `mysqldump`/`mariadb-dump` file, a plain-format `pg_dump`
  file or a `sqlite3 .dump`. Compression is detected from the file's content, not its name. A file that looks like it
  came from another engine gets a warning (not a block).
- Type the database name to confirm: the restore runs every statement in the file against it, and existing tables
  may be dropped or overwritten.
- Read-only connections can't restore; the menu item says why.
- **Always into the open database:** `USE`, `CREATE DATABASE`, `DROP DATABASE`, `ALTER DATABASE <name>` (and their
  `SCHEMA` synonyms on MySQL/MariaDB), PostgreSQL `COMMENT ON DATABASE` and psql `\connect` are removed from the file.
  This is what lets a production dump restore into a local copy under another name. A file that switches between two or more
  databases (`--databases a b`, `--all-databases`) is refused when the second one appears.
- **Data only tables** are added to an existing table on restore: the table is not created or replaced, so it has to
  exist already with matching columns.
- **PostgreSQL, tables chosen per table:** with DROP on, the foreign keys of a Data only table to tables the file
  recreates are added back after the data, so its rows must match the backed-up tables or the restore fails. A table
  backed up with data that references a Structure only table fails its foreign key on restore if it has rows pointing
  there.
- Client commands are refused, for security: psql meta-commands other than `\restrict`/`\unrestrict` (`\!`, `\copy`,
  `\i`, …) and mysql client commands (`system`, `source`, …). A dump file is untrusted input, and these could run
  programs or read files on the DBZuper server.
- Built-in can't run `COPY … FROM stdin` (the `pg_dump` default for data): such files need the native method, which
  needs `psql`.
- **Stops at the first failing statement**, and shows its number, the start of the statement and the database's error.
    - PostgreSQL and SQLite: all or nothing. The restore runs in one transaction, so a failure changes nothing; the
      database stays locked until the restore finishes.
    - MySQL/MariaDB: DDL commits on its own, so the statements before the failing one stay applied.
- **Upload:** the file is sent in pieces, and a dropped connection picks up where the server left off. Keep the dialog
  open until the upload finishes: closing it stops the upload. An upload with no progress for 10 minutes
  (`DBZUPER_TRANSFER_UPLOAD_IDLE_MINUTES`) is abandoned. The largest file accepted is 20 GB by default
  (`DBZUPER_TRANSFER_MAX_BYTES`).
- After a restore the schema is reloaded, and one history entry ("Restore: …") is added when history is on.

### Limits

- One backup or restore per database at a time; a second one is refused ("A backup of this database is already
  running"). Other databases and users run side by side, up to the number of workers.
- "Waiting for a free worker…" means every worker is busy. "No background worker is running" means none is started;
  see [self-hosting.md](self-hosting.md#backup-and-restore).
- Only the person who started a backup or restore can see, download or cancel it.

## Managing databases

On a server connection saved without a database (MySQL, MariaDB or PostgreSQL), you can create, rename and drop
databases, and change a database's default collation, without writing SQL. SQLite connections and connections saved
with a fixed database don't have these actions.

- **Where:** the **New database** button and each row's **⋯** menu (Rename…, Change collation…, Drop…) on the databases
  page. **New database…** is also at the bottom of the database switcher in the workspace header and in the command
  palette (Ctrl/⌘+K). System databases get no **⋯** menu.
- **SQL preview:** every dialog shows the exact SQL it will run before you confirm, with a Copy button. It updates as
  you change the inputs.
- **Read-only connections:** the actions are shown disabled with "This connection is read-only" (the palette leaves
  New database… out).
- **History:** each completed action adds a history entry when the connection keeps history.

### New database

- Enter a name. On MySQL and MariaDB, also pick a character set and collation (the server's defaults are
  pre-selected); the collation list follows the character set. PostgreSQL has no options here.
- DBZuper opens the new database when it is created.

### Dropping

- Type the database name to confirm.
- Refused while a backup, restore or rename of that database is running, and on PostgreSQL while other sessions are
  connected (the dialog says how many).
- DBZuper's own layout, pins and schema snapshots for that database are deleted; history stays.

### Changing the collation (MySQL and MariaDB)

- Sets the database's default character set and collation. It only affects tables created afterwards; existing tables
  keep theirs.
- PostgreSQL can't change a database's collation.

### Renaming

- **PostgreSQL:** runs `ALTER DATABASE … RENAME TO …`. It needs no other sessions connected to the database (the
  dialog says how many), and a login that owns it (or a superuser) with `CREATEDB`.
- **MySQL and MariaDB** have no rename, so DBZuper moves everything: it creates the new database, moves the tables
  (metadata only, so it takes seconds at any size), rebuilds views, triggers, routines and events in it, and drops the
  old, empty database. The preview lists every step.
- **Checks before you confirm.** The dialog shows what will move, and Rename stays disabled while any of these blocks
  it:
    - the new name exists, or a backup, restore or rename of the database is running;
    - the login lacks a privilege it needs to recreate the objects as they are, including a privilege to set another
      account as `DEFINER` on objects it doesn't own (the dialog names the objects and the privilege);
    - other sessions have the database selected;
    - routines or events the login can't see;
    - MariaDB packages in the database (they can't be moved to another database);
    - views that mention `old.` in a way DBZuper can't safely rewrite: a two-part `old.x` while a table alias or a
      table named like the database is in scope, or `old.` followed by something that isn't one of the database's
      objects. A table or column that merely has the same name as the database (`old.old.id`, `` `old` AS `old` ``)
      is fine;
    - binary logging is on and the server's function restrictions would refuse recreating a routine or trigger.
- **Warnings:**
    - Triggers, routines and events that mention `old.` in a way DBZuper can't safely rewrite are left as written and
      listed (they resolve names only when they run, so they don't stop the rename, but may still refer to the old
      name).
    - Grants on the old name don't move (database, table and routine level); re-grant them on the new one.
    - Views and routines in other databases that mention the old name will break. Triggers and events elsewhere aren't
      scanned.
    - Stop writes to the database first: for a moment while triggers are dropped and recreated, writes from other
      sessions skip them.
- **Lock wait:** each step waits at most 10 seconds for a metadata lock; a busy table fails the step instead of
  hanging.
- **If a step fails,** DBZuper undoes the completed steps in reverse and shows the failing step, the error and whether
  the undo worked. The undo drops the new database only while it is empty. If the undo also fails, the dialog lists
  what is in each database now (tables, views, triggers, procedures, functions and events by name; on PostgreSQL,
  whether each database exists) and offers the captured definitions as SQL to copy; they recreate the objects in the
  old database. Closing the tab doesn't stop a rename that has started. If the request dies anyway (crash, server
  restart), or the undo failed, the databases page shows an **Interrupted** banner: the steps that completed (or which
  undo step failed), what is in each database, the definitions to copy, and **Dismiss** once you've sorted it out.
  While it is active, another rename or a backup or restore of either name is refused.
- **DBZuper's own data follows the rename:** layouts, pins, schema snapshots, history and the last-opened database move
  to the new name; if that fails, the rename still stands and a warning says so (dropping warns the same way when its
  layout and pins couldn't be cleared). Other saved connections that point at the old name are not updated.

## Managing tables

From a table's right-click menu in the workspace sidebar you can rename, duplicate, empty and drop a table, and change
its properties, without writing SQL. They work on every engine, on fixed-database connections and inside a server
connection's database.

- **Where:** right-click a table (or open its menu from the keyboard) and use the items below the separator:
  **Rename…**, **Duplicate…**, **Properties…**, then **Empty…** and **Drop…**. An item the engine or object doesn't
  support isn't shown.
- **SQL preview:** every dialog shows the exact SQL it will run before you confirm, with a Copy button. It updates as
  you change the inputs.
- **Read-only connections:** the items are shown disabled with "This connection is read-only".
- **Pending edits:** Rename, Properties, Empty and Drop are disabled with "Save or discard this table's pending
  changes first" while the table has unsaved edits. Duplicate is not affected.
- **History:** each completed action adds a history entry when the connection keeps history.
- **Busy database:** an action is refused while a backup, restore or database rename involving this database is
  running.
- **Lock wait:** on MySQL and MariaDB, and on PostgreSQL, the action waits at most 10 seconds for a lock (shown in the
  preview), so a busy table fails instead of hanging.

What each engine supports:

| Action      | MySQL / MariaDB                            | PostgreSQL                                        | SQLite                                      |
| ----------- | ------------------------------------------ | ------------------------------------------------- | ------------------------------------------- |
| Rename…     | `RENAME TABLE`                             | `ALTER TABLE … RENAME TO`                         | `ALTER TABLE … RENAME TO`                   |
| Duplicate…  | yes                                        | yes                                               | yes                                         |
| Empty…      | `TRUNCATE TABLE`                           | `TRUNCATE TABLE`, with a Reset ID counters option | `DELETE FROM`, then the ID counter is reset |
| Drop…       | `DROP TABLE`                               | `DROP TABLE`                                      | `DROP TABLE`                                |
| Properties… | engine, collation, auto-increment, comment | comment, next ID value                            | not available                               |

Views get Rename… (not on SQLite) and Drop… only.

### Renaming

- Enter a new name. It must not exist and must fit the engine's limit (64 characters on MySQL and MariaDB, 63 bytes on
  PostgreSQL).
- Foreign keys follow the rename. Views, triggers and routines that use the old name as written may stop working;
  DBZuper lists the ones it finds as warnings (they don't block the rename).
- Open tabs on the table are renamed in place, and its pins and layout position follow.

### Duplicating

- Enter a name for the copy (it starts as `<table>_copy`) and choose whether to **Copy rows** (on by default). Duplicate
  never writes into an existing table.
- The copy has the same columns, types, defaults, primary key, indexes, checks and comment (and, on MySQL and MariaDB,
  engine and collation). **Not copied:** triggers on SQLite; foreign keys, triggers and grants on MySQL, MariaDB and
  PostgreSQL (SQLite keeps the foreign keys); on PostgreSQL also row-level policies. The preview lists what isn't copied.
- The copy gets its own ID counter; it never shares the original's.
- On PostgreSQL and SQLite it runs as one transaction. On MySQL and MariaDB, if copying the rows fails, the new table
  is dropped again.

### Emptying

- Type the table name to confirm. The dialog shows the table's approximate row count.
- MySQL, MariaDB and SQLite reset the ID counter (the dialog says so). On PostgreSQL, **Reset ID counters** is on by
  default.
- Refused on MySQL, MariaDB and PostgreSQL while other tables have foreign keys that reference this one (the dialog
  lists them as `child.column → this`). On SQLite it is refused when the delete would cascade into, or set NULL or
  the default in, another table (`ON DELETE CASCADE`, `SET NULL`, `SET DEFAULT`); with `RESTRICT` or no action it is a
  warning instead, because the delete fails while rows in the other table reference these.

### Dropping

- Type the table (or view) name to confirm. There is no `CASCADE` and no `IF EXISTS`.
- Refused while other tables have foreign keys that reference it. Views that use it are listed as a warning (MySQL,
  MariaDB and SQLite would leave them broken; PostgreSQL refuses and shows its error).
- Open tabs on it close, and its pins and layout entries are deleted.

### Properties

- **MySQL and MariaDB:** change the storage engine, the collation (with **Convert existing text columns**, on by
  default, or default-only, where existing columns keep theirs), the next auto-increment value (only when the table
  has an auto-increment column; InnoDB won't go below the highest value + 1) and the comment (up to 2048
  characters). One `ALTER TABLE` contains only what changed, and Apply stays disabled until something does.
- **PostgreSQL:** change the comment and the next ID value of an identity or serial column.
- SQLite tables have no properties.

### Big tables

When a table has more than about 1,000,000 rows or is over 1 GB, an action that rewrites or copies it (engine or
collation change with conversion, duplicate with rows) warns first: it may take a while and blocks writes to the table
meanwhile. The warning doesn't block the action.

## Themes

Dark is the default for new visitors; an appearance already chosen in the browser (including "system") is kept. Switch
any time with the theme button in the header or sidebar, "Toggle theme" in the command palette (Ctrl/⌘+K), or
Settings > Appearance.
