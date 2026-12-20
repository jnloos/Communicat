# Database backup

`backup:run` runs on the scheduler (hourly by default), whether or not `STUDY_MODE` is on. The default
connection decides what it does; other drivers are refused.

| Env | Default | Meaning |
|---|---|---|
| `BACKUP_ENABLED` | `true` | Switch for the scheduled run. |
| `BACKUP_SCHEDULE` | `0 * * * *` | Cron expression of the run; empty or invalid falls back to the default. |
| `BACKUP_KEEP` | `48` | Only the newest copies stay (empty = 48; at least 1 always stays). |
| `BACKUP_PATH` | `storage/app/backups` | Where the copies go. A relative path is relative to the project root. |
| `BACKUP_MYSQLDUMP` | `mysqldump` | mysql only: the binary (a full path if it is not on the PATH). |

Only the newest `BACKUP_KEEP` `backup-*.sqlite` and `backup-*.sql.gz` files stay (no other file is
touched). A copy is written as `<name>.part` and renamed when it is complete, so a listing never shows a
half-written file; a failing backup deletes the `.part` file, and the next run removes a `.part` older
than 2 hours left by a killed run.

Files from the former `study:backup` (`study-*` in `storage/app/study/backups`) are no longer listed,
rotated or deleted. Move or delete them by hand.

**sqlite:** `VACUUM INTO` (one consistent snapshot while workers write) to
`backup-<date>-<time>.sqlite`.

**mysql / mariadb:** `mysqldump --single-transaction --quick --routines --no-tablespaces --hex-blob`,
streamed into `backup-<date>-<time>.sql.gz`. The password goes to mysqldump in `MYSQL_PWD`, never on the
command line. A non-zero exit fails the backup.
The copy is **not** opened or restored automatically: test a restore by hand now and then, on another
machine:

```
gunzip -c backup-<date>-<time>.sql.gz | mysql -u <user> -p <scratch_db>
```

## Failure

A failed backup is written to the log (message only) and, when `DISCORD_WEBHOOK_URL` is set, sent to the
Discord channel. Without a webhook the log is the only trace. A success is silent. The webhook URL is a
secret: `.env` only, never commit it; an error sending the message logs only the exception class.

## Settings page

Admins find the copies under Settings, Backups (`/settings/backups`): the latest backup on top, then the
list newest first, each with a download. Only names of the form `backup-YYYY-MM-DD-HHMMSS.sqlite|.sql.gz`
that exist in the backup folder can be downloaded.

## Restore

**sqlite:** stop all workers and the web app, copy the chosen file over the database file (remove a
leftover `-wal`/`-shm` next to it), start again.

**mysql:** stop all workers and the web app, then `gunzip -c <file> | mysql -u <user> -p <db>` (the dump
drops and recreates each table), start again.

## Off-host copy

The backups sit on the same VM and do not survive losing it. Ship the folder elsewhere too, for example a
cron job running `rclone copy storage/app/backups remote:backups`.
