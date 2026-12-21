# Backup and restore procedure — Intelligent ERP (v1.4)

This procedure covers everything needed to rebuild the ERP's business data
after a disk failure, a bad migration, a wrong bulk edit, or a move to a new
machine.

## 1. What must be backed up

| Item | Where it lives | Why it matters | Covered by |
|---|---|---|---|
| **PostgreSQL database** `erp` | Docker volume `erp-ai_pgdata` (dev) / `erp-prod_pgdata_prod` (prod) | All business data: customers, sales, invoices, stock, payroll, users, audit log, RAG embeddings (pgvector) | `backup-db.ps1` (`.dump`) |
| **Attachments** (instrument scans, uploaded files) | `backend/storage/app/private` (dev: in the project folder; prod: inside the backend container) | Not stored in Postgres; the DB only keeps their paths | `backup-db.ps1` (`-files.zip`) |
| **`.env`** | project root | `APP_KEY` decrypts encrypted columns and signs sessions; `JWT_SECRET` signs logins; DB password | `backup-db.ps1 -IncludeEnv`, or keep a copy in a password manager |
| Source code | Git | Rebuild images | Git remote |
| Ollama model (~20 GB) | volume `erp-ai_ollama_data` | Can be re-downloaded (`ollama pull`) | **Not backed up** on purpose |

> If `.env` is lost, a database backup can still be restored, but every user
> must log in again and any data encrypted with the old `APP_KEY` is unreadable.
> Keep a copy of `.env` somewhere safe, **separate from the dumps**.

## 2. Backup policy

| Setting | Value |
|---|---|
| Method | Logical dump, `pg_dump -Fc` (compressed, restorable table by table) |
| Frequency | Daily at 02:00, plus a manual backup before every upgrade, migration or bulk import |
| Retention | Last 14 daily backups locally (`-Keep 14`); copy at least one per week off the machine |
| 3-2-1 rule | 3 copies, on 2 different media, 1 off-site (external drive, NAS or cloud folder) |
| Recovery point objective (RPO) | ≤ 24 h of data loss |
| Recovery time objective (RTO) | ≤ 1 h to have the ERP running again |
| Restore test | Once a month, restore the latest dump into a test stack (section 6) |

## 3. Backing up

All commands run in PowerShell from the project folder
(`odoo-like-stage-dete 1.4\odoo-like-stage-dete`). The stack must be running
(`start.bat`).

### 3.1 Manual backup (development stack)

```powershell
.\scripts\backup-db.ps1
```

### 3.2 Manual backup (production stack)

```powershell
.\scripts\backup-db.ps1 -Prod -OutDir E:\erp-backups -Keep 30
```

The script:

1. runs `pg_dump` **inside** the db container and copies the file out
   (piping binary data through PowerShell would corrupt it);
2. checks the dump with `pg_restore --list` and refuses an empty one;
3. writes a SHA-256 checksum and a JSON manifest (time, Postgres version,
   Git commit of the code, table count, size);
4. zips the attachments folder;
5. deletes backups older than the newest `-Keep` (use `-Keep 0` to keep all).

Output, in `backups\` by default (already ignored by Git):

```
erp-dev-20261220-020000.dump          the database
erp-dev-20261220-020000.dump.sha256   checksum
erp-dev-20261220-020000.json          manifest
erp-dev-20261220-020000-files.zip     attachments (only if there are any)
```

Options: `-NoFiles` (skip attachments), `-IncludeEnv` (also copy `.env` —
contains secrets, store encrypted).

### 3.3 Scheduled daily backup (Windows Task Scheduler)

Run once in PowerShell **as the user who runs Docker Desktop**:

```powershell
$dir = "D:\stage d'ete 2026\stage d'ete 2026\odoo-like-stage-dete 1.4\odoo-like-stage-dete"
$action  = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$dir\scripts\backup-db.ps1`" -Keep 14" -WorkingDirectory $dir
$trigger = New-ScheduledTaskTrigger -Daily -At 2am
Register-ScheduledTask -TaskName 'ERP daily backup' -Action $action -Trigger $trigger -Description 'pg_dump of the ERP database'
```

Add `-Prod -OutDir <folder>` to the argument string for the production stack.
Check the task's *Last Run Result* (0 = success) in Task Scheduler each week,
and that a new `.dump` appears in the folder.

### 3.4 Off-site copy

Copy the newest `.dump`, `.sha256`, `.json` and `-files.zip` to an external
drive or cloud folder at least weekly, for example:

```powershell
robocopy .\backups E:\erp-backups erp-*.* /XO
```

### 3.5 Manual equivalent (Linux server, no scripts)

```bash
docker compose -f docker-compose.prod.yml -p erp-prod exec -T db \
  pg_dump -U erp -d erp -Fc -f /tmp/erp.dump
docker compose -f docker-compose.prod.yml -p erp-prod cp db:/tmp/erp.dump ./erp-$(date +%F).dump
docker compose -f docker-compose.prod.yml -p erp-prod exec -T db rm /tmp/erp.dump
sha256sum erp-$(date +%F).dump > erp-$(date +%F).dump.sha256
```

## 4. Restoring

> **A restore replaces the whole database.** Everything entered after the
> backup was taken is lost. Warn users and stop work in the ERP first.

### 4.1 Choose the backup

Open the `.json` manifests and pick the newest backup **taken before** the
problem started. Note its `git_commit`: the code must be at that version or
newer (the backend runs newer migrations automatically on start; it cannot
undo migrations from a newer version).

### 4.2 Run the restore

```powershell
.\scripts\restore-db.ps1 -File .\backups\erp-dev-20261220-020000.dump -WithFiles
```

Production:

```powershell
.\scripts\restore-db.ps1 -Prod -File E:\erp-backups\erp-prod-20261220-020000.dump -WithFiles
```

The script:

1. checks the SHA-256 (refuses a damaged or modified dump);
2. asks you to type the database name (`erp`) to confirm;
3. takes a **safety backup** of the current database into `backups\pre-restore`
   (so the restore itself can be undone);
4. stops `backend` and `ai-service` so nothing writes during the restore;
5. drops and recreates the database, runs `pg_restore --exit-on-error`;
6. refreshes statistics (`ANALYZE`), restores attachments (`-WithFiles`),
   starts the services again and prints table and user counts.

If any step fails, the services are left stopped and the script prints the
exact command to put the safety backup back.

Options: `-Force` (no confirmation prompt — for scripted test restores only),
`-NoSafetyBackup` (when the current database is already unusable).

### 4.3 Restoring on a new machine

1. Install Docker Desktop, copy the project folder (or `git clone`).
2. Put the saved `.env` in the project root (otherwise `start.bat` creates a
   new one with new secrets — see the warning in section 1).
3. Run `start.bat` once so the containers and an empty database exist.
4. Run `.\scripts\restore-db.ps1 -File <dump> -WithFiles`.

### 4.4 Restoring a single table

Useful when one table was damaged and the rest must not go back in time.
Restore the dump into a temporary database, then copy the rows you need:

```powershell
docker compose cp .\backups\erp-dev-20261220-020000.dump db:/tmp/r.dump
docker compose exec -T db createdb -U erp erp_recover
docker compose exec -T db pg_restore -U erp -d erp_recover --no-owner /tmp/r.dump
docker compose exec db psql -U erp -d erp_recover
```

Inspect the data, copy it over (`\copy` or `INSERT ... SELECT` via `dblink`),
then `dropdb -U erp erp_recover`.

## 5. Checks after a restore

- [ ] The script printed `Restore OK` with the expected table and user counts.
- [ ] Log in to the app as an admin.
- [ ] The newest invoice / sale order / stock move is the one expected at the backup time.
- [ ] Dashboard figures load without errors.
- [ ] Open an instrument with an attachment and download it (checks `-WithFiles`).
- [ ] Ask the assistant a question about a document (checks the pgvector embeddings).
- [ ] `docker compose logs backend --tail 50` shows no migration errors.
- [ ] Record the restore (date, dump used, reason, who) in the operations log.

## 6. Monthly restore test

A backup that has never been restored is not a backup. Once a month, restore
the newest dump into a separate, throwaway database on the same server and
compare row counts:

```powershell
$f = (Get-ChildItem .\backups\erp-*.dump | Sort-Object Name -Descending)[0].FullName
docker compose cp $f db:/tmp/t.dump
docker compose exec -T db createdb -U erp erp_restore_test
docker compose exec -T db pg_restore -U erp -d erp_restore_test --no-owner --exit-on-error /tmp/t.dump
docker compose exec -T db psql -U erp -d erp_restore_test -c "SELECT count(*) FROM users;"
docker compose exec -T db dropdb -U erp erp_restore_test
docker compose exec -T db rm /tmp/t.dump
```

## 7. Known pitfalls

- **Dev and prod use the same database image** (`pgvector/pgvector:pg16`), so
  a dump from either restores into the other. Production used plain
  `postgres:16-alpine` until December 2026, which has no pgvector. If a
  production database was created with that older image, do not just restart
  it on the new one (see the next point): take a backup with
  `backup-db.ps1 -Prod`, remove the volume, start the stack, and restore it.
- **Never copy the raw volume between images.** alpine (musl) and debian
  (glibc) sort text differently, which corrupts text indexes (see
  README → Troubleshooting). A `pg_dump`/`pg_restore` rebuilds indexes and
  avoids this; if you did copy files, run `REINDEX DATABASE erp;`.
- **Postgres major version.** Restore into Postgres 16 or newer. A dump made
  by a newer `pg_dump` cannot be read by an older `pg_restore`.
- **`docker compose down -v` deletes the database volume.** Take a backup first.
- **Disk space.** Keep free space of at least 3× the dump size on the backup disk.
